<?php

declare(strict_types=1);

namespace App\Event\Radio;

use App\Entity\Station;
use App\Entity\StationQueue;
use App\Radio\AutoDJ\BuildQueueContext;
use App\Utilities\Time;
use DateTimeImmutable;
use Symfony\Contracts\EventDispatcher\Event;

final class BuildQueue extends Event
{
    /** @var StationQueue[] */
    private array $nextSongs = [];

    private DateTimeImmutable $expectedCueTime;

    private readonly BuildQueueContext $context;

    public function __construct(
        Station $station,
        ?DateTimeImmutable $expectedCueTime = null,
        ?DateTimeImmutable $expectedPlayTime = null,
        ?string $lastPlayedSongId = null,
        bool $isInterrupting = false
    ) {
        $this->expectedCueTime = $expectedCueTime ?? Time::nowUtc();

        $this->context = new BuildQueueContext(
            $station,
            $expectedPlayTime ?? Time::nowUtc(),
            $lastPlayedSongId,
            $isInterrupting
        );
    }

    public function getContext(): BuildQueueContext
    {
        return $this->context;
    }

    public function getStation(): Station
    {
        return $this->context->station;
    }

    public function getExpectedCueTime(): DateTimeImmutable
    {
        return $this->expectedCueTime;
    }

    /**
     * Can be a few seconds later than the queue row's play time when a schedule starts,
     * since Liquidsoap can change tracks early
     */
    public function getExpectedPlayTime(): DateTimeImmutable
    {
        return $this->context->expectedPlayTime;
    }

    public function getLastPlayedSongId(): ?string
    {
        return $this->context->lastPlayedSongId;
    }

    public function isInterrupting(): bool
    {
        return $this->context->isInterrupting;
    }

    /**
     * @return StationQueue[]
     */
    public function getNextSongs(): array
    {
        return $this->nextSongs;
    }

    /**
     * @param StationQueue|StationQueue[]|null $nextSongs
     * @return bool
     */
    public function setNextSongs(StationQueue|array|null $nextSongs): bool
    {
        if (null === $nextSongs) {
            return false;
        }

        if (!is_array($nextSongs)) {
            if ($this->context->lastPlayedSongId === $nextSongs->song_id) {
                return false;
            }

            $this->nextSongs = [$nextSongs];
        } else {
            if (empty($nextSongs)) {
                return false;
            }

            $this->nextSongs = $nextSongs;
        }

        $this->stopPropagation();
        return true;
    }

    public function __toString(): string
    {
        return !empty($this->nextSongs)
            ? implode(', ', array_map('strval', $this->nextSongs))
            : 'No Song';
    }
}
