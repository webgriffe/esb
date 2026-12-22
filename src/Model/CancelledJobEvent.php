<?php

declare(strict_types=1);

namespace Webgriffe\Esb\Model;

final class CancelledJobEvent implements JobEventInterface
{
    public function __construct(
        private readonly \DateTime $time,
    ) {
    }

    public function getTime(): \DateTime
    {
        return $this->time;
    }
}
