<?php

declare(strict_types=1);

namespace App\Radio\AutoDJ\RemoteUrl;

use App\Container\EntityManagerAwareTrait;
use App\Container\LoggerAwareTrait;
use App\Entity\Enums\PlaylistSources;
use App\Entity\Station;
use App\Entity\StationPlaylist;
use App\Entity\StationQueue;
use DateTimeImmutable;
use Psr\SimpleCache\CacheInterface;

final class RemotePlaylistPause
{
    use EntityManagerAwareTrait;
    use LoggerAwareTrait;

    public const int FAILURE_PAUSE_SECONDS = 120;

    public function __construct(
        private readonly CacheInterface $cache,
        private readonly RemotePlayDuration $remotePlayDuration
    ) {
    }

    public function isActive(StationPlaylist $playlist): bool
    {
        return $this->cache->has($this->getCacheKey($playlist));
    }

    /**
     * Does not change an already active pause
     */
    public function discardFailedRow(StationQueue $failedRow, string $reason): void
    {
        $playlist = $failedRow->playlist;
        if ($playlist !== null && !$this->isActive($playlist)) {
            $this->pauseAfterFailure($playlist, $reason);
        }

        $this->em->remove($failedRow);
        $this->em->flush();
    }

    public function pauseAfterFailure(StationPlaylist $playlist, string $reason): void
    {
        $this->logger->warning(
            "Remote URL playlist \"{$playlist->name}\" failed and is paused.",
            [
                'reason' => $reason,
                'seconds' => self::FAILURE_PAUSE_SECONDS,
            ]
        );

        $this->pauseFor($playlist, self::FAILURE_PAUSE_SECONDS);
    }

    /**
     * Pauses the currently playing remote URL playlist for as long as its pick would have played
     */
    public function pauseCurrentRemote(Station $station, DateTimeImmutable $now): void
    {
        $playlist = $station->current_song?->playlist;
        if ($playlist === null || $playlist->source !== PlaylistSources::RemoteUrl) {
            return;
        }

        $pauseSeconds = (int) ceil($this->remotePlayDuration->forQueueing($playlist, $now));
        if ($pauseSeconds <= 0) {
            return;
        }

        $this->logger->info(
            "Remote URL playlist \"{$playlist->name}\" was skipped and is paused.",
            [
                'seconds' => $pauseSeconds,
            ]
        );

        $this->pauseFor($playlist, $pauseSeconds);
    }

    /**
     * @param positive-int $seconds
     */
    private function pauseFor(StationPlaylist $playlist, int $seconds): void
    {
        $this->cache->set($this->getCacheKey($playlist), true, $seconds);
    }

    private function getCacheKey(StationPlaylist $playlist): string
    {
        return "remote_playlist_pause.{$playlist->id}";
    }
}
