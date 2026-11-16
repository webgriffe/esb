<?php

declare(strict_types=1);

namespace Webgriffe\Esb\Service;

use Amp\Promise;
use Webgriffe\Esb\Model\JobInterface;

use function Amp\call;

final class BatchManager implements BatchManagerInterface
{
    /**
     * @var array<string, JobInterface>
     */
    private array $batch = [];

    public function __construct(
        private readonly QueueBackendInterface $queueBackend,
        private readonly int $batchSize,
    ) {
    }

    /**
     * @inheritdoc
     */
    public function enqueue(JobInterface $job): Promise
    {
        return call(function () use ($job) {
            $jobExists = yield $this->queueBackend->jobExists($job->getUuid());
            if ($jobExists) {
                throw new \RuntimeException(
                    sprintf(
                        'A job with UUID "%s" already exists but this should be a new job.',
                        $job->getUuid()
                    )
                );
            }
            $this->batch[$job->getUuid()] = $job;

            $count = count($this->batch);
            if ($count < $this->batchSize) {
                return 0;   //Number of jobs actually added to the queue
            }

            return yield $this->flush();
        });
    }

    /**
     * @inheritdoc
     */
    public function flush(): Promise
    {
        return call(function () {
            if ($this->batch === []) {
                return 0;
            }

            // The batch is emptied before enqueueing because a failed enqueueJobs() may have already put some of the
            // jobs in the queue, and retrying them would queue those jobs twice
            $jobs = $this->batch;
            $this->batch = [];

            return yield $this->queueBackend->enqueueJobs($jobs);
        });
    }
}
