<?php

declare(strict_types=1);

namespace App\Radio\AutoDJ;

use App\Entity\Station;
use DateTimeImmutable;

final readonly class BuildQueueContext
{
    public function __construct(
        public Station $station,
        public DateTimeImmutable $expectedPlayTime,
        public ?string $lastPlayedSongId,
        public bool $isInterrupting
    ) {
    }

    public function withExpectedPlayTime(DateTimeImmutable $expectedPlayTime): self
    {
        return new self(
            $this->station,
            $expectedPlayTime,
            $this->lastPlayedSongId,
            $this->isInterrupting
        );
    }
}
