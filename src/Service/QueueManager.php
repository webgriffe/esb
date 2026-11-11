<?php

declare(strict_types=1);

namespace Webgriffe\Esb\Service;

use Amp\Beanstalk\BeanstalkClient;
use function Amp\call;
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

final class QueueManager implements ProducerQueueManagerInterface, WorkerQueueManagerInterface
{
    private const DEFAULT_BATCH_ID = 'default';

    /**
     * @var BeanstalkClient
     */
    private $beanstalkClient;

    /**
     * @var ElasticSearch
     */
    private $elasticSearch;

    /**
     * @var FlowConfig
     */
    private $flowConfig;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var array<string, array<string, JobInterface>>
     */
    private $batches = [];

    /**
     * @TODO This map is static because it must be shared between each QueueManager instance: it could be refactored
     *       extracting the mapping service to a dedicated class
     * @var int[]
     */
    private static $uuidToBeanstalkIdMap = [];
    /**
     * @var int
     */
    private $batchSize;

    public function __construct(
        FlowConfig $flowConfig,
        BeanstalkClient $beanstalkClient,
        ElasticSearch $elasticSearch,
        LoggerInterface $logger,
        int $batchSize
    ) {
        $this->flowConfig = $flowConfig;
        $this->beanstalkClient = $beanstalkClient;
        $this->elasticSearch = $elasticSearch;
        $this->logger = $logger;
        $this->batchSize = $batchSize;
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
    public function enqueue(JobInterface $job, ?string $batchId = null): Promise
    {
        if ($batchId === null) {
            $batchId = self::DEFAULT_BATCH_ID;
        }

        return call(function () use ($job, $batchId) {
            $jobExists = yield $this->jobExists($job->getUuid());
            if ($jobExists) {
                throw new \RuntimeException(
                    sprintf(
                        'A job with UUID "%s" already exists but this should be a new job.',
                        $job->getUuid()
                    )
                );
            }
            $this->addJobToBatch($batchId, $job);

            $count = count($this->getBatch($batchId));
            if ($count < $this->batchSize) {
                return 0;   //Number of jobs actually added to the queue
            }

            yield from $this->processBatch($batchId);
            return $count;
        });
    }

    /**
     * @inheritdoc
     */
    public function flush(?string $batchId = null): Promise
    {
        if ($batchId === null) {
            $batchId = self::DEFAULT_BATCH_ID;
        }

        return call(function () use ($batchId) {
            $jobsCount = count($this->getBatch($batchId));
            if ($jobsCount > 0) {
                yield from $this->processBatch($batchId);
            }
            return $jobsCount;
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

            list($jobBeanstalkId, $jobUuid) = $rawJob;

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
            yield $this->beanstalkClient->release($jobBeanstalkId, $delay);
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
            yield $this->beanstalkClient->delete($jobBeanstalkId);
        });
    }

    /**
     * @inheritdoc
     */
    public function isEmpty(string $queueName): Promise
    {
        return call(function () use ($queueName) {
            $tubeStats = yield $this->beanstalkClient->getTubeStats($queueName);
            return ($tubeStats->currentJobsReady + $tubeStats->currentJobsReserved + $tubeStats->currentJobsDelayed) === 0;
        });
    }

    /**
     * @param string $jobUuid
     * @return Promise<bool>
     */
    private function jobExists(string $jobUuid): Promise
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
     * @return \Generator<Promise>
     */
    private function processBatch(string $batchId): \Generator
    {
        $this->logger->debug('Processing batch');
        $result = yield $this->elasticSearch->bulkIndexJobs($this->getBatch($batchId), $this->flowConfig->getTube());

        if ($result['errors'] === true) {
            foreach ($result['items'] as $item) {
                if (!array_key_exists('index', $item)) {
                    $this->logger->error(
                        'Unexpected response item in bulk index response',
                        ['bulk_index_response_item' => $item, 'batch_id' => $batchId]
                    );
                    continue;
                }
                $itemStatusCode = $item['index']['status'] ?? null;
                if (!$this->isSuccessfulStatusCode($itemStatusCode)) {
                    $uuid = $item['index']['_id'];
                    $this->removeJobFromBatch($batchId, $uuid);
                    $this->logger->error(
                        'Job could not be indexed in ElasticSearch',
                        ['bulk_index_response_item' => $item, 'batch_id' => $batchId]
                    );
                }
            }
        }

        $beanstalkIdsByUuid = [];
        foreach ($this->getBatch($batchId) as $singleJob) {
            $jobBeanstalkId = yield $this->beanstalkClient->put(
                $singleJob->getUuid(),
                $singleJob->getTimeout(),
                $singleJob->getDelay(),
                $singleJob->getPriority()
            );
            $beanstalkIdsByUuid[$singleJob->getUuid()] = $jobBeanstalkId;
            if ($singleJob instanceof Job) {
                $singleJob->setBeanstalkId($jobBeanstalkId);
            }
            $this->logger->info(
                'Successfully enqueued a new Job',
                [
                    'flow_name' => $this->flowConfig->getName(),
                    'job_uuid' => $singleJob->getUuid(),
                    'payload_data' => NonUtf8Cleaner::clean($singleJob->getPayloadData()),
                    'batch_id' => $batchId
                ]
            );
        }

        // Store each Job's Beanstalk id so it can later be cancelled (deleted from the tube) while still unreserved.
        // Only the id is updated: workers may already have reserved and updated some of these Jobs in the meantime.
        $updateResult = yield $this->elasticSearch->updateJobsBeanstalkId(
            $beanstalkIdsByUuid,
            $this->flowConfig->getTube()
        );
        if ($updateResult['errors'] === true) {
            foreach ($updateResult['items'] as $item) {
                $itemStatusCode = $item['update']['status'] ?? null;
                if (!$this->isSuccessfulStatusCode($itemStatusCode)) {
                    $this->logger->warning(
                        'Could not store the Beanstalk id of a Job in ElasticSearch, it will not be cancellable',
                        ['bulk_update_response_item' => $item, 'batch_id' => $batchId]
                    );
                }
            }
        }

        $this->clearBatch($batchId);
    }

    /**
     * @param JobInterface $job
     * @param int $jobBeanstalkId
     */
    private function saveJobBeanstalkId(JobInterface $job, int $jobBeanstalkId): void
    {
        self::$uuidToBeanstalkIdMap[$job->getUuid()] = $jobBeanstalkId;
    }

    /**
     * @param JobInterface $job
     * @return int
     */
    private function getJobBeanstalkId(JobInterface $job): int
    {
        $uuid = $job->getUuid();
        if (array_key_exists($uuid, self::$uuidToBeanstalkIdMap)) {
            return self::$uuidToBeanstalkIdMap[$uuid];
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

    public function isSuccessfulStatusCode(?int $statusCode): bool
    {
        return $statusCode !== null && $statusCode >= 200 && $statusCode < 300;
    }

    /**
     * @param string $batchId
     * @return array<string, JobInterface>
     */
    private function getBatch(string $batchId): array
    {
        return $this->batches[$batchId] ?? [];
    }

    private function addJobToBatch(string $batchId, JobInterface $job): void
    {
        $this->batches[$batchId][$job->getUuid()] = $job;
    }

    private function removeJobFromBatch(string $batchId, string $jobUuid): void
    {
        unset($this->batches[$batchId][$jobUuid]);
    }

    private function clearBatch(string $batchId): void
    {
        if (!array_key_exists($batchId, $this->batches)) {
            return;
        }

        $this->batches[$batchId] = [];
    }
}
