<?php

declare(strict_types=1);

namespace Webgriffe\Esb;

use Amp\Promise;

/**
 * @internal
 */
interface WorkerInstanceInterface
{
    /** @return Promise<void> */
    public function boot(): Promise;

    public function getWorker(): WorkerInterface;
}
