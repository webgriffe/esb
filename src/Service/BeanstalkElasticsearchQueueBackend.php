<?php

declare(strict_types=1);

namespace Webgriffe\Esb\Service;

use Amp\Beanstalk\BeanstalkClient;
use Amp\Beanstalk\Stats\Tube;
use Amp\Http\Client\HttpException;
use Amp\Promise;
use Psr\Log\LoggerInterface;
use Webgriffe\AmpElasticsearch\Error as ElasticSearchError;
use Webgriffe\Esb\Exception\ElasticSearch\JobNotFoundException;
use Webgriffe\Esb\Exception\FatalQueueException;
use Webgriffe\Esb\Model\FlowConfig;
use Webgriffe\Esb\Model\Job;
use Webgriffe\Esb\Model\JobInterface;
use Webgriffe\Esb\NonUtf8Cleaner;
use Webmozart\Assert\Assert;

use function Amp\call;

/**
 * @internal
 */
final class BeanstalkElasticsearchQueueBackend implements QueueBackendInterface
{
    /**
     * @var array<string, int>
     */
    private array $uuidToBeanstalkIdMap = [];

    public function __construct(
        private readonly FlowConfig $flowConfig,
        private readonly BeanstalkClient $beanstalkClient,
        private readonly ElasticSearch $elasticSearch,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @inheritdoc
     */
    public function boot(): Promise
    {
        return call(function () {
            if ($this->flowConfig->hasAdditionalIndexConfiguration()) {
                $indexExists = yield $this->elasticSearch->indexExists($this->flowConfig->getTube());
                if (!$indexExists) {
                    yield $this->elasticSearch->setElasticSearchIndex($this->flowConfig->getTube());
                    $this->logger->debug(
                        'Successfully created ElasticSearch index',
                        ['index' => $this->flowConfig->getTube()]
                    );
                }

                if ($this->flowConfig->getElasticSearchIndexUpdateSettingsBody()) {
                    yield $this->elasticSearch->setElasticSearchIndexSettings(
                        $this->flowConfig->getTube(),
                        $this->flowConfig->getElasticSearchIndexUpdateSettingsBody()
                    );
                    $this->logger->debug(
                        'Successfully set ElasticSearch index settings',
                        [
                            'index' => $this->flowConfig->getTube(),
                            'body' => $this->flowConfig->getElasticSearchIndexUpdateSettingsBody()
                        ]
                    );
                }

                if ($this->flowConfig->getElasticSearchIndexUpdateMappingBody()) {
                    yield $this->elasticSearch->setElasticSearchIndexMapping(
                        $this->flowConfig->getTube(),
                        $this->flowConfig->getElasticSearchIndexUpdateMappingBody()
                    );
                    $this->logger->debug(
                        'Successfully set ElasticSearch index mapping',
                        [
                            'index' => $this->flowConfig->getTube(),
                            'body' => $this->flowConfig->getElasticSearchIndexUpdateMappingBody()
                        ]
                    );
                }

                if ($this->flowConfig->getElasticSearchIndexUpdateAliasesBody() !== null) {
                    $elasticSearchIndexUpdateAliases = $this->flowConfig->getElasticSearchIndexUpdateAliasesBody();
                    foreach ($elasticSearchIndexUpdateAliases as $aliasName => $aliasBody) {
                        yield $this->elasticSearch->setElasticSearchIndexAlias(
                            $this->flowConfig->getTube(),
                            $aliasName,
                            $aliasBody
                        );
                        $this->logger->debug(
                            'Successfully set ElasticSearch index alias',
                            [
                                'index' => $this->flowConfig->getTube(),
                                'alias' => $aliasName,
                                'body' => $aliasBody
                            ]
                        );
                    }
                }
            }

            //Producer
            yield $this->beanstalkClient->use($this->flowConfig->getTube());

            //Worker
            yield $this->beanstalkClient->watch($this->flowConfig->getTube());
            yield $this->beanstalkClient->ignore('default');
        });
    }

    /**
     * @inheritdoc
     */
    public function getNextJob(): Promise
    {
        return call(function () {
            try {
                $rawJob = yield $this->beanstalkClient->reserve();
            } catch (\Exception $ex) {
                throw new FatalQueueException($ex->getMessage(), $ex->getCode(), $ex);
            }

            Assert::isArray($rawJob);
            [$jobBeanstalkId, $jobUuid] = $rawJob;
            Assert::integer($jobBeanstalkId);
            Assert::string($jobUuid);

            try {
                /** @var Job $job */
                $job = yield $this->elasticSearch->fetchJob($jobUuid, $this->flowConfig->getTube());
            } catch (\Throwable $exception) {
                if ($this->isElasticSearchUnavailable($exception)) {
                    yield $this->beanstalkClient->release($jobBeanstalkId);

                    throw new FatalQueueException($exception->getMessage(), $exception->getCode(), $exception);
                }

                yield $this->beanstalkClient->bury($jobBeanstalkId);

                throw new JobNotFoundException($jobUuid, 0, $exception);
            }

            $job->setBeanstalkId($jobBeanstalkId);
            $this->saveJobBeanstalkId($job, $jobBeanstalkId);

            return $job;
        });
    }

    /**
     * @inheritdoc
     */
    public function updateJob(JobInterface $job): Promise
    {
        return call(function () use ($job) {
            yield $this->elasticSearch->indexJob($job, $this->flowConfig->getTube());
        });
    }

    /**
     * @inheritdoc
     */
    public function requeue(JobInterface $job, int $delay = 0): Promise
    {
        return call(function () use ($job, $delay) {
            //Leave the job in Elasticsearch. Only delete it from Beanstalk
            $jobBeanstalkId = $this->getJobBeanstalkId($job);
            try {
                yield $this->beanstalkClient->release($jobBeanstalkId, $delay);
            } finally {
                $this->forgetJobBeanstalkId($job);
            }
        });
    }

    /**
     * @inheritdoc
     */
    public function dequeue(JobInterface $job): Promise
    {
        return call(function () use ($job) {
            //Leave the job in Elasticsearch. Only delete it from Beanstalk
            $jobBeanstalkId = $this->getJobBeanstalkId($job);
            try {
                yield $this->beanstalkClient->delete($jobBeanstalkId);
            } finally {
                $this->forgetJobBeanstalkId($job);
            }
        });
    }

    /**
     * @inheritdoc
     */
    public function isEmpty(string $queueName): Promise
    {
        return call(function () use ($queueName) {
            $tubeStats = yield $this->beanstalkClient->getTubeStats($queueName);
            Assert::isInstanceOf($tubeStats, Tube::class);
            Assert::integer($tubeStats->currentJobsReady);
            Assert::integer($tubeStats->currentJobsReserved);
            Assert::integer($tubeStats->currentJobsDelayed);
            return ($tubeStats->currentJobsReady + $tubeStats->currentJobsReserved + $tubeStats->currentJobsDelayed) === 0;
        });
    }

    /**
     * @return Promise<bool>
     */
    public function jobExists(string $jobUuid): Promise
    {
        return call(function () use ($jobUuid) {
            try {
                yield $this->elasticSearch->fetchJob($jobUuid, $this->flowConfig->getTube());
                return true;
            } catch (JobNotFoundException $exception) {
                return false;
            }
        });
    }

    /**
     * @param JobInterface[] $jobs
     *
     * @return Promise<int>
     */
    public function enqueueJobs(array $jobs): Promise
    {
        return call(function () use ($jobs) {
            //Make sure that the jobs array is indexed by job uuid
            $jobs = array_combine(
                array_map(
                    function (JobInterface $job) {
                        return $job->getUuid();
                    },
                    $jobs,
                ),
                $jobs,
            );

            $this->logger->debug('Enqueuing jobs batch...');
            $result = yield $this->elasticSearch->bulkCreateJobs($jobs, $this->flowConfig->getTube());

            Assert::isArray($result);
            if (($result['errors'] ?? null) === true) {
                Assert::keyExists($result, 'items');
                Assert::isArray($result['items']);
                foreach ($result['items'] as $item) {
                    if (!is_array($item) || !is_array($item['create'] ?? null)) {
                        $this->logger->error(
                            'Unexpected response item in bulk index response',
                            ['bulk_index_response_item' => $item]
                        );
                        continue;
                    }
                    $itemStatusCode = $item['create']['status'] ?? null;
                    Assert::nullOrInteger($itemStatusCode);
                    if (!$this->isSuccessfulStatusCode($itemStatusCode)) {
                        $uuid = $item['create']['_id'];
                        Assert::string($uuid);
                        unset($jobs[$uuid]);
                        $this->logger->error(
                            'Job could not be indexed in ElasticSearch',
                            ['bulk_index_response_item' => $item]
                        );
                    }
                }
            }

            $beanstalkIdsByUuid = [];
            foreach ($jobs as $singleJob) {
                $jobBeanstalkId = yield $this->beanstalkClient->put(
                    $singleJob->getUuid(),
                    $singleJob->getTimeout(),
                    $singleJob->getDelay(),
                    $singleJob->getPriority()
                );
                Assert::integer($jobBeanstalkId);
                $beanstalkIdsByUuid[$singleJob->getUuid()] = $jobBeanstalkId;
                if ($singleJob instanceof Job) {
                    $singleJob->setBeanstalkId($jobBeanstalkId);
                }
                $this->logger->info(
                    'Successfully enqueued a new Job',
                    [
                        'flow_name' => $this->flowConfig->getName(),
                        'job_uuid' => $singleJob->getUuid(),
                        'payload_data' => NonUtf8Cleaner::clean($singleJob->getPayloadData())
                    ]
                );
            }

            // Store each Job's Beanstalk id so it can later be cancelled (deleted from the tube) while still unreserved.
            // Only the id is updated: workers may already have reserved and updated some of these Jobs in the meantime.
            $updateResult = yield $this->elasticSearch->updateJobsBeanstalkId(
                $beanstalkIdsByUuid,
                $this->flowConfig->getTube()
            );
            Assert::isArray($updateResult);
            if (($updateResult['errors'] ?? null) === true) {
                Assert::keyExists($updateResult, 'items');
                Assert::isArray($updateResult['items']);
                foreach ($updateResult['items'] as $item) {
                    $itemStatusCode = is_array($item) && is_array($item['update'] ?? null)
                        ? ($item['update']['status'] ?? null)
                        : null;
                    if (!is_int($itemStatusCode) || !$this->isSuccessfulStatusCode($itemStatusCode)) {
                        $this->logger->warning(
                            'Could not store the Beanstalk id of a Job in ElasticSearch, it will not be cancellable',
                            ['bulk_update_response_item' => $item]
                        );
                    }
                }
            }

            // Return the number of jobs that were actually enqueued
            return count($jobs);
        });
    }

    private function saveJobBeanstalkId(JobInterface $job, int $jobBeanstalkId): void
    {
        $this->uuidToBeanstalkIdMap[$job->getUuid()] = $jobBeanstalkId;
    }

    private function forgetJobBeanstalkId(JobInterface $job): void
    {
        unset($this->uuidToBeanstalkIdMap[$job->getUuid()]);
    }

    private function getJobBeanstalkId(JobInterface $job): int
    {
        $uuid = $job->getUuid();
        if (array_key_exists($uuid, $this->uuidToBeanstalkIdMap)) {
            return $this->uuidToBeanstalkIdMap[$uuid];
        }

        throw new \RuntimeException("Unknown Beanstalk id for job {$uuid}");
    }

    private function isElasticSearchUnavailable(\Throwable $exception): bool
    {
        // Only failures that do not depend on the job itself are fatal: stopping the ESB because of a single broken
        // job would make it loop on that job forever.
        if ($exception instanceof HttpException) {
            return true;
        }

        return $exception instanceof ElasticSearchError && $exception->getCode() >= 500;
    }

    private function isSuccessfulStatusCode(?int $statusCode): bool
    {
        return $statusCode !== null && $statusCode >= 200 && $statusCode < 300;
    }
}
