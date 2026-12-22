<?php

declare(strict_types=1);

namespace Webgriffe\Esb\Console\Controller;

use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use Amp\Http\Status;
use Amp\Promise;
use Webgriffe\Esb\Model\CancelledJobEvent;
use Webgriffe\Esb\Model\Job;
use Webgriffe\Esb\Model\JobInterface;
use Webgriffe\Esb\Model\WorkedJobEvent;
use Webmozart\Assert\Assert;

use function Amp\call;

/**
 * @internal
 */
class JobController extends AbstractController
{
    /**
     * @return Promise<Response>
     */
    public function __invoke(Request $request, string $flow, string $jobId): Promise
    {
        return call(function () use ($jobId, $flow, $request) {
            $job = yield $this->getElasticsearch()->fetchJob($jobId, $flow);
            Assert::isInstanceOf($job, JobInterface::class);

            $queryParams = [];
            parse_str($request->getUri()->getQuery(), $queryParams);
            $requeued = (bool)($queryParams['requeued'] ?? false);
            $cancelled = $queryParams['cancelled'] ?? null;

            $lastEvent = $job->getLastEvent();
            $canCancel = $job instanceof Job
                && $job->getBeanstalkId() !== null
                && !$lastEvent instanceof WorkedJobEvent
                && !$lastEvent instanceof CancelledJobEvent;

            return new Response(
                Status::OK,
                [],
                $this->getTwig()->render(
                    'job.html.twig',
                    [
                        'flow' => $flow,
                        'job' => $job,
                        'requeued' => $requeued,
                        'cancelled' => $cancelled,
                        'canCancel' => $canCancel,
                    ]
                )
            );
        });
    }
}
