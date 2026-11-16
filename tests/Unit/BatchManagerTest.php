<?php
declare(strict_types=1);

namespace Webgriffe\Esb\Unit;

use Amp\PHPUnit\AsyncTestCase;
use Webgriffe\Esb\FakeQueueBackend;
use Webgriffe\Esb\Model\Job;
use Webgriffe\Esb\Service\BatchManager;

class BatchManagerTest extends AsyncTestCase
{
    public function testAJobWithTheSameUuidOfABatchedJobIsRejected(): \Generator
    {
        $queueBackend = new FakeQueueBackend([]);
        $batchManager = new BatchManager($queueBackend, 1000);
        $firstJob = new Job(['name' => 'first'], uuid: 'duplicated-uuid');
        yield $batchManager->enqueue($firstJob);

        try {
            yield $batchManager->enqueue(new Job(['name' => 'second'], uuid: 'duplicated-uuid'));
            $this->fail('A job with a duplicated UUID should be rejected');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('duplicated-uuid', $exception->getMessage());
        }

        yield $batchManager->flush();
        $this->assertSame([$firstJob], $queueBackend->enqueuedJobs);
    }
}
