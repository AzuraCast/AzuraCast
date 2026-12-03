<?php

declare(strict_types=1);

namespace App\Event\Radio;

use App\Entity\Station;
use App\Entity\StationQueue;
use App\Utilities\Time;
use DateTimeImmutable;
use Symfony\Contracts\EventDispatcher\Event;

final class BuildQueue extends Event
{
    /** @var StationQueue[] */
    private array $nextSongs = [];

    private DateTimeImmutable $expectedCueTime;

    private DateTimeImmutable $expectedPlayTime;

    public function __construct(
        private readonly Station $station,
        ?DateTimeImmutable $expectedCueTime = null,
        ?DateTimeImmutable $expectedPlayTime = null,
        private readonly ?string $lastPlayedSongId = null,
        private readonly bool $isInterrupting = false
    ) {
        $this->expectedCueTime = $expectedCueTime ?? Time::nowUtc();
        $this->expectedPlayTime = $expectedPlayTime ?? Time::nowUtc();
    }

    public function getStation(): Station
    {
        return $this->station;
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
        return $this->expectedPlayTime;
    }

    public function getLastPlayedSongId(): ?string
    {
        return $this->lastPlayedSongId;
    }

    public function isInterrupting(): bool
    {
        return $this->isInterrupting;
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
            if ($this->isRepeatOfLastSong($nextSongs)) {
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

    /**
     * Remote URL items share the playlist name as their song, so only media items count as repeats.
     */
    private function isRepeatOfLastSong(StationQueue $nextSong): bool
    {
        return $nextSong->media !== null && $this->lastPlayedSongId === $nextSong->song_id;
    }
}
