<?php

declare(strict_types=1);

namespace Webgriffe\Esb\Service;

use Amp;
use Amp\Http\Client\Response;
use Amp\Promise;
use Generator;
use Symfony\Component\Serializer\Exception\ExceptionInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Webgriffe\AmpElasticsearch\Client;
use Webgriffe\AmpElasticsearch\Error;
use Webgriffe\Esb\Exception\ElasticSearch\JobNotFoundException;
use Webgriffe\Esb\Model\Job;
use Webgriffe\Esb\Model\JobInterface;
use Webmozart\Assert\Assert;

/**
 * @internal
 */
class ElasticSearch
{
    private const NO_SHARD_AVAILABLE_INDEX_MAX_RETRY = 10;

    /**
     * @param NormalizerInterface&DenormalizerInterface $normalizer
     */
    public function __construct(
        private readonly Client $client,
        private readonly NormalizerInterface $normalizer,
    ) {
        Assert::isInstanceOf($normalizer, DenormalizerInterface::class);    // @phpstan-ignore-line
    }

    /**
     * @return Promise<null>
     */
    public function indexJob(JobInterface $job, string $indexName): Promise
    {
        return Amp\call(function () use ($job, $indexName) {
            yield from $this->doIndexJob($job, $indexName);
        });
    }

    /**
     * The jobs whose UUID already exists in the index are not overwritten: they are reported as failed items in the
     * bulk response.
     *
     * @param JobInterface[] $jobs
     *
     * @return Promise<array<string, mixed>>
     */
    public function bulkCreateJobs(array $jobs, string $indexName): Promise
    {
        return Amp\call(function () use ($jobs, $indexName) {
            return yield from $this->doBulkCreateJobs($jobs, $indexName);
        });
    }

    /**
     * Partially updates only the Beanstalk id of the given Jobs, leaving the rest of each document untouched. A full
     * re-index must be avoided here: once a Job has been put on the tube a worker may have already reserved it and
     * indexed new events, which a full re-index of the producer's (stale) copy would silently overwrite.
     *
     * @param array<array-key, int> $beanstalkIdsByUuid
     *
     * @return Promise<array<string, mixed>>
     */
    public function updateJobsBeanstalkId(array $beanstalkIdsByUuid, string $indexName): Promise
    {
        return Amp\call(function () use ($beanstalkIdsByUuid, $indexName) {
            $body = [];
            foreach ($beanstalkIdsByUuid as $uuid => $beanstalkId) {
                $body[] = ['update' => ['_id' => (string) $uuid]];
                $body[] = ['doc' => ['beanstalkId' => $beanstalkId]];
            }
            if ($body === []) {
                return ['errors' => false, 'items' => []];
            }

            return yield $this->client->bulk($body, $indexName);
        });
    }

    /**
     * @return Promise<JobInterface>
     */
    public function fetchJob(string $uuid, string $indexName): Promise
    {
        return Amp\call(function () use ($uuid, $indexName) {
            try {
                $response = yield from $this->doFetchJob($uuid, $indexName);
            } catch (Error $error) {
                if ($error->getCode() === 404) {
                    throw new JobNotFoundException($uuid);
                }
                throw $error;
            }

            Assert::isArray($response);
            Assert::keyExists($response, '_source');
            return $this->normalizer->denormalize($response['_source'], Job::class, 'json');
        });
    }

    public function getClient(): Client
    {
        return $this->client;
    }

    /**
     * @return Promise<bool>
     */
    public function indexExists(string $indexName): Promise
    {
        return Amp\call(function () use ($indexName) {
            try {
                yield $this->client->existsIndex($indexName);
                return true;
            } catch (Error $error) {
                if ($error->getCode() === 404) {
                    return false;
                }
                throw $error;
            }
        });
    }

    /**
     * @return Promise<Response>
     */
    public function setElasticSearchIndex(string $indexName): Promise
    {
        return $this->client->createIndex($indexName);
    }

    /**
     * @param array<string, mixed> $updateSettingsBody
     *
     * @return Promise<Response>
     */
    public function setElasticSearchIndexSettings(string $indexName, ?array $updateSettingsBody = null): Promise
    {
        return $this->client->updateIndexSettings($indexName, $updateSettingsBody);
    }

    /**
     * @param array<string, mixed> $updateMappingBody
     *
     * @return Promise<Response>
     */
    public function setElasticSearchIndexMapping(string $indexName, ?array $updateMappingBody = null): Promise
    {
        return $this->client->updateMappings($indexName, $updateMappingBody);
    }

    /**
     * @param array<string, mixed> $aliasBody
     *
     * @return Promise<Response>
     */
    public function setElasticSearchIndexAlias(string $indexName, string $aliasName, ?array $aliasBody = null): Promise
    {
        return $this->client->createOrUpdateAlias($indexName, $aliasName, $aliasBody);
    }

    /**
     * @return Generator<Promise<Response|null>>
     * @throws ExceptionInterface
     */
    private function doIndexJob(JobInterface $job, string $indexName): Generator
    {
        $normalizedJob = (array)$this->normalizer->normalize($job, 'json');

        $retry = 0;
        while (true) {
            try {
                return yield $this->client->indexDocument($indexName, $job->getUuid(), $normalizedJob);
            } catch (Error $error) {
                if (self::getErrorType($error) === 'no_shard_available_action_exception' &&
                    ++$retry <= self::NO_SHARD_AVAILABLE_INDEX_MAX_RETRY) {
                    // TODO Log no shard available and number of retrials
                    yield Amp\delay(1000);

                    continue;
                }

                throw $error;
            }
        }
    }

    /**
     * @param JobInterface[] $jobs
     *
     * @return Generator<Promise<Response>>
     * @throws ExceptionInterface
     */
    private function doBulkCreateJobs(array $jobs, string $indexName): Generator
    {
        $body = [];
        foreach ($jobs as $job) {
            $body[] = ['create' => ['_id' => $job->getUuid()]];
            $body[] = (array)$this->normalizer->normalize($job, 'json');
        }

        return yield $this->client->bulk($body, $indexName);
    }

    /**
     * @return Generator<Promise<null>>
     */
    private function doFetchJob(string $uuid, string $indexName): Generator
    {
        $retry = 0;
        while (true) {
            try {
                return yield $this->client->getDocument($indexName, $uuid);
            } catch (Error $error) {
                if (self::getErrorType($error) === 'no_shard_available_action_exception' &&
                    ++$retry < self::NO_SHARD_AVAILABLE_INDEX_MAX_RETRY) {
                    // TODO Log no shard available retrials
                    yield Amp\delay(1000);

                    continue;
                }

                throw $error;
            }
        }
    }

    private static function getErrorType(Error $error): ?string
    {
        $errorDetails = $error->getData()['error'] ?? null;
        if (!is_array($errorDetails) || !is_string($errorDetails['type'] ?? null)) {
            return null;
        }

        return $errorDetails['type'];
    }
}
