<?php

declare(strict_types=1);

namespace Webgriffe\Esb\Integration;

use Amp\Beanstalk\BeanstalkClient;
use Amp\Failure;
use Amp\Http\Client\SocketException;
use Amp\Http\Client\TimeoutException;
use Pheanstalk\Values\TubeName;
use Psr\Log\NullLogger;
use Webgriffe\AmpElasticsearch\Error;
use Webgriffe\Esb\BeanstalkTestCase;
use Webgriffe\Esb\Exception\ElasticSearch\JobNotFoundException;
use Webgriffe\Esb\Exception\FatalQueueException;
use Webgriffe\Esb\Model\FlowConfig;
use Webgriffe\Esb\Service\BeanstalkElasticsearchQueueBackend;
use Webgriffe\Esb\Service\ElasticSearch;

class BeanstalkElasticsearchQueueBackendTest extends BeanstalkTestCase
{
    private const TUBE = 'queue_backend_test_tube';
    private const JOB_UUID = 'c9c1d4e2-6a0c-4d0c-9a53-0d2bb2d8d6f1';

    private ?BeanstalkClient $beanstalkClient = null;

    protected function tearDownAsync(): void
    {
        $this->beanstalkClient?->quit();
    }

    /**
     * @dataProvider elasticSearchUnavailableProvider
     *
     * @return \Generator<mixed>
     */
    public function testGetNextJobReleasesJobAndThrowsFatalExceptionWhenElasticSearchIsUnavailable(
        string $errorType
    ): \Generator {
        $error = $this->createError($errorType);
        $queueBackend = yield from $this->createQueueBackendFailingToFetchJobsWith($error);
        $this->putJobInTube();

        try {
            yield $queueBackend->getNextJob();
            $this->fail('The expected FatalQueueException has not been thrown');
        } catch (FatalQueueException $exception) {
            $this->assertSame($error, $exception->getPrevious());
        }

        $this->assertReadyJobsCountInTube(1, self::TUBE);
        $this->assertReservedJobsCountInTube(0, self::TUBE);
        $this->assertBuriedJobsCountInTube(0, self::TUBE);
    }

    /**
     * @dataProvider jobSpecificErrorProvider
     *
     * @return \Generator<mixed>
     */
    public function testGetNextJobBuriesJobAndThrowsJobNotFoundExceptionWhenJobCannotBeFetchedForJobSpecificReasons(
        string $errorType
    ): \Generator {
        $queueBackend = yield from $this->createQueueBackendFailingToFetchJobsWith($this->createError($errorType));
        $this->putJobInTube();

        try {
            yield $queueBackend->getNextJob();
            $this->fail('The expected JobNotFoundException has not been thrown');
        } catch (JobNotFoundException $exception) {
            $this->assertStringContainsString(self::JOB_UUID, $exception->getMessage());
        }

        $this->assertReadyJobsCountInTube(0, self::TUBE);
        $this->assertReservedJobsCountInTube(0, self::TUBE);
        $this->assertBuriedJobsCountInTube(1, self::TUBE);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function elasticSearchUnavailableProvider(): array
    {
        return [
            'connection error' => ['connection_error'],
            'timeout' => ['timeout'],
            'internal server error' => ['internal_server_error'],
            'service unavailable' => ['service_unavailable'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function jobSpecificErrorProvider(): array
    {
        return [
            'job not found' => ['job_not_found'],
            'bad request' => ['bad_request'],
            'job document cannot be denormalized' => ['denormalization_error'],
        ];
    }

    private function createError(string $errorType): \Throwable
    {
        return match ($errorType) {
            'connection_error' => new SocketException('Connection refused'),
            'timeout' => new TimeoutException('Inactivity timeout exceeded'),
            'internal_server_error' => new Error(null, 500),
            'service_unavailable' => new Error('{"error":{"type":"no_shard_available_action_exception"}}', 503),
            'job_not_found' => new JobNotFoundException(self::JOB_UUID),
            'bad_request' => new Error(null, 400),
            'denormalization_error' => new \RuntimeException('Cannot denormalize the job'),
            default => throw new \InvalidArgumentException("Unknown error type \"$errorType\""),
        };
    }

    private function putJobInTube(): void
    {
        $this->pheanstalk->useTube(new TubeName(self::TUBE));
        $this->pheanstalk->put(self::JOB_UUID);
    }

    /**
     * @return \Generator<mixed, mixed, mixed, BeanstalkElasticsearchQueueBackend>
     */
    private function createQueueBackendFailingToFetchJobsWith(\Throwable $error): \Generator
    {
        $elasticSearch = $this->createMock(ElasticSearch::class);
        $elasticSearch->method('fetchJob')->willReturn(new Failure($error));

        $this->setTimeout(5000);
        $this->beanstalkClient = new BeanstalkClient(self::getBeanstalkdConnectionUri());
        $queueBackend = new BeanstalkElasticsearchQueueBackend(
            new FlowConfig(
                self::TUBE,
                [
                    'description' => 'Queue backend test flow',
                    'es_index_settings' => null,
                    'es_index_mapping' => null,
                    'es_index_aliases' => null,
                    'producer' => ['service' => 'unused', 'batch_size' => 1000],
                    'worker' => ['service' => 'unused', 'instances' => 1, 'error_retry_delay' => 0, 'max_retry' => 5],
                    'dependencies' => [
                        'enabled' => false,
                        'flows' => [],
                        'delay_after_idle_time' => 1000,
                        'initial_polling_interval' => 1000,
                        'maximum_polling_interval' => 60000,
                        'polling_interval_multiplier' => 2.0,
                    ],
                ]
            ),
            $this->beanstalkClient,
            $elasticSearch,
            new NullLogger(),
        );
        yield $queueBackend->boot();

        return $queueBackend;
    }
}
