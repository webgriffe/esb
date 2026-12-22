<?php

declare(strict_types=1);

namespace Webgriffe\Esb\Console\Controller;

use Amp\Beanstalk\BeanstalkClient;
use Amp\Http\Server\FormParser\Form;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use Amp\Promise;
use Psr\Log\LoggerInterface;
use Twig\Environment;
use Webgriffe\Esb\FlowManager;
use Webgriffe\Esb\Model\JobInterface;
use Webgriffe\Esb\Model\RequeuedJobEvent;
use Webgriffe\Esb\NonUtf8Cleaner;
use Webgriffe\Esb\Service\ElasticSearch;
use Webmozart\Assert\Assert;
use function Amp\call;
use function Amp\Http\Server\FormParser\parseForm;

/**
 * @internal
 */
class MassActionController extends AbstractController
{
    /**
     * Hard cap on how many jobs a single "select all matching" mass action can touch in one request. Elasticsearch
     * itself refuses to paginate past index.max_result_window (10000 by default) without a scroll/search-after,
     * which this simple action does not implement.
     */
    private const SELECT_ALL_MATCHING_MAX_JOBS = 10000;

    public const SELECTED_JOBS_FIELD_NAME = 'selected[]';
    public const SELECT_ALL_MATCHING_FIELD_NAME = 'select-all-matching';
    public const ACTION_FIELD_NAME = 'job-select-action';
    public const ACTION_REQUEUE = 'requeue';

    public function __construct(
        Environment $twig,
        FlowManager $flowManager,
        ElasticSearch $elasticSearch,
        private readonly LoggerInterface $logger,
        private readonly BeanstalkClient $beanstalkClient,
    ) {
        parent::__construct($twig, $flowManager, $elasticSearch);
    }

    /**
     * @return Promise<Response>
     */
    public function __invoke(Request $request, string $flow): Promise
    {
        return call(function () use ($request, $flow) {
            /** @var Form $form */
            $form = yield parseForm($request);
            $action = $form->getValue(self::ACTION_FIELD_NAME);

            $queryParams = [];
            parse_str($request->getUri()->getQuery(), $queryParams);
            $query = $queryParams['query'] ?? '';
            Assert::string($query);
            $page = $queryParams['page'] ?? '1';
            Assert::string($page);

            if ($form->getValue(self::SELECT_ALL_MATCHING_FIELD_NAME) === '1') {
                // The user asked for every job matching the current search, not just the ones checked on this
                // page (which, with a filter/pagination active, are never the same thing).
                $jobs = yield from $this->fetchAllMatchingJobIds($flow, $query);
            } else {
                $jobs = $form->getValueArray(self::SELECTED_JOBS_FIELD_NAME);
            }

            if ($action === self::ACTION_REQUEUE) {
                yield from $this->requeue($jobs, $flow);
            }
            $jobsCount = count($jobs);

            $redirectQuery = http_build_query([
                'query' => $query,
                'page' => $page,
                'massActionSuccess' => $action,
                'massActionCount' => $jobsCount,
            ]);

            return new Response(302, ['Location' => ["/flow/$flow?$redirectQuery"]]);
        });
    }

    /**
     * @return \Generator<int, Promise<mixed>, mixed, array<string>>
     */
    private function fetchAllMatchingJobIds(string $flow, string $query): \Generator
    {
        $response = yield $this->getElasticsearch()->getClient()->uriSearchOneIndex(
            $flow,
            $query,
            ['size' => self::SELECT_ALL_MATCHING_MAX_JOBS, '_source' => 'false']
        );

        Assert::isArray($response);
        Assert::isArray($response['hits'] ?? null);
        $hits = $response['hits'];
        Assert::isArray($hits['total'] ?? null);
        $totalMatching = $hits['total']['value'] ?? null;
        Assert::integer($totalMatching);
        Assert::isArray($hits['hits'] ?? null);
        $ids = [];
        foreach ($hits['hits'] as $hit) {
            Assert::isArray($hit);
            Assert::string($hit['_id'] ?? null);
            $ids[] = $hit['_id'];
        }

        if ($totalMatching > count($ids)) {
            $this->logger->warning(
                'A "select all matching" mass action matched more jobs than the maximum supported in one go; ' .
                'only a subset was processed.',
                [
                    'flow' => $flow,
                    'query' => $query,
                    'total_matching' => $totalMatching,
                    'processed' => count($ids),
                    'max_supported' => self::SELECT_ALL_MATCHING_MAX_JOBS,
                ]
            );
        }

        return $ids;
    }

    /**
     * @param array<string> $jobs
     *
     * @return \Generator<int, mixed, mixed, void>
     */
    private function requeue(array $jobs, string $flow): \Generator
    {
        foreach ($jobs as $jobId) {
            $job = yield $this->getElasticsearch()->fetchJob($jobId, $flow);
            Assert::isInstanceOf($job, JobInterface::class);
            $job->addEvent(new RequeuedJobEvent(new \DateTime()));
            yield $this->getElasticsearch()->indexJob($job, $flow);

            yield $this->beanstalkClient->use($flow);
            /** @var int $jobBeanstalkId */
            $jobBeanstalkId = yield $this->beanstalkClient->put(
                $job->getUuid(),
                $job->getTimeout(),
                $job->getDelay(),
                $job->getPriority()
            );
            // Partial update only: a worker may have already reserved the Job and indexed new events.
            yield $this->getElasticsearch()->updateJobsBeanstalkId([$job->getUuid() => $jobBeanstalkId], $flow);

            $this->logger->info(
                'Successfully re-queued a Job',
                [
                    'job_beanstalk_id' => $jobBeanstalkId,
                    'job_uuid' => $job->getUuid(),
                    'payload_data' => NonUtf8Cleaner::clean($job->getPayloadData())
                ]
            );
        }
    }
}
