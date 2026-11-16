<?php
declare(strict_types=1);

namespace Webgriffe\Esb\Unit;

use Amp\Iterator;
use Amp\PHPUnit\AsyncTestCase;
use Amp\Producer;
use Amp\Promise;
use Amp\Success;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Webgriffe\Esb\DateTimeBuilder;
use Webgriffe\Esb\FakeQueueBackend;
use Webgriffe\Esb\Model\FlowConfig;
use Webgriffe\Esb\Model\Job;
use Webgriffe\Esb\ProducerInstance;
use Webgriffe\Esb\RepeatProducerInterface;
use Webgriffe\Esb\Service\BatchManagerFactory;
use Webgriffe\Esb\Service\CronProducersServer;
use Webgriffe\Esb\Service\HttpProducersServer;

class ProducerInstanceTest extends AsyncTestCase
{
    public function testJobsProducedBeforeAProducerErrorAreQueued(): \Generator
    {
        $firstJob = new Job(['name' => 'first']);
        $secondJob = new Job(['name' => 'second']);
        $queueBackend = new FakeQueueBackend([]);
        $logHandler = new TestHandler();
        $logger = new Logger('test', [$logHandler]);
        $producerInstance = new ProducerInstance(
            $this->createFlowConfig(),
            $this->createProducerFailingAfter([$firstJob, $secondJob]),
            $logger,
            new HttpProducersServer(0, $logger, null),
            new CronProducersServer(new DateTimeBuilder(), $logger),
            $queueBackend,
            new BatchManagerFactory(1000),
        );

        $jobsCount = yield $producerInstance->produceAndQueueJobs();

        $this->assertSame(2, $jobsCount);
        $this->assertSame([$firstJob, $secondJob], $queueBackend->enqueuedJobs);
        $this->assertTrue($logHandler->hasErrorThatContains('An error occurred producing/queueing jobs'));
    }

    /**
     * @param Job[] $jobs
     */
    private function createProducerFailingAfter(array $jobs): RepeatProducerInterface
    {
        return new class($jobs) implements RepeatProducerInterface {
            /**
             * @param Job[] $jobs
             */
            public function __construct(private readonly array $jobs)
            {
            }

            public function init(): Promise
            {
                return new Success();
            }

            public function produce(mixed $data = null): Iterator
            {
                return new Producer(function (callable $emit) {
                    foreach ($this->jobs as $job) {
                        yield $emit($job);
                    }

                    throw new \RuntimeException('Producer failure');
                });
            }

            public function getInterval(): int
            {
                return 1000;
            }
        };
    }

    private function createFlowConfig(): FlowConfig
    {
        return new FlowConfig(
            'producer_instance_test',
            [
                'description' => 'Producer instance test flow',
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
        );
    }
}
