<?php

declare(strict_types=1);

namespace App\Radio\AutoDJ\RemoteUrl;

use App\Entity\Enums\PlaylistRemoteTypes;
use App\Entity\Enums\PlaylistTypes;
use App\Entity\StationPlaylist;
use App\Entity\StationQueue;
use App\Radio\AutoDJ\Scheduler;
use App\Utilities\Time;
use DateTimeImmutable;

final readonly class RemotePlayDuration
{
    public const int MIN_PLAY_SECONDS = 60;

    public function __construct(
        private Scheduler $scheduler
    ) {
    }

    public function hasMinimumPlayTimeAt(
        StationPlaylist $playlist,
        DateTimeImmutable $playAt
    ): bool {
        $remainingSeconds = $this->getRemainingScheduleSeconds($playlist, $playAt);

        return $remainingSeconds === null
            || $remainingSeconds >= self::MIN_PLAY_SECONDS;
    }

    public function hasScheduleBlockWithMinimumPlayTimeAt(
        StationPlaylist $playlist,
        DateTimeImmutable $playAt
    ): bool {
        $remainingSeconds = $this->getRemainingScheduleSeconds($playlist, $playAt);

        return $remainingSeconds !== null
            && $remainingSeconds >= self::MIN_PLAY_SECONDS;
    }

    public function forQueueing(
        StationPlaylist $playlist,
        DateTimeImmutable $playAt,
        ?float $entryDuration = null
    ): float {
        $remainingSeconds = $this->getRemainingScheduleSeconds($playlist, $playAt);
        $playSeconds = $entryDuration ?? $this->getPlaySeconds($playlist, $remainingSeconds);

        return ($remainingSeconds === null)
            ? $playSeconds
            : min($playSeconds, $remainingSeconds);
    }

    /**
     * Recomputes a queued remote item before it's sent to Liquidsoap to correct for queue drifts.
     * Entries can only get shorter, since the queue row doesn't store their length.
     */
    public function forAnnotation(StationQueue $queueRow): float
    {
        $playlist = $queueRow->playlist;
        $queuedSeconds = (float) ($queueRow->duration ?? 0);

        if ($playlist === null) {
            return $queuedSeconds;
        }

        $playAt = $this->getAnnotationPlayTime($queueRow);
        $remainingSeconds = $this->getRemainingScheduleSeconds($playlist, $playAt);

        if ($remainingSeconds === null) {
            return $queuedSeconds;
        }

        if ($playlist->remote_type === PlaylistRemoteTypes::Playlist) {
            return min($queuedSeconds, $remainingSeconds);
        }

        return $this->forQueueing($playlist, $playAt);
    }

    private function getRemainingScheduleSeconds(
        StationPlaylist $playlist,
        DateTimeImmutable $playAt
    ): ?float {
        $scheduleBlock = $this->scheduler->getActiveScheduleBlock($playlist, $playAt);
        if ($scheduleBlock === null) {
            return null;
        }

        return (float) max(0, $scheduleBlock->end->getTimestamp() - $playAt->getTimestamp());
    }

    private function getPlaySeconds(StationPlaylist $playlist, ?float $remainingSeconds): float
    {
        if ($remainingSeconds !== null && $playlist->type === PlaylistTypes::Standard) {
            return $remainingSeconds;
        }

        return (float) ($playlist->remote_play_minutes * 60);
    }

    private function getAnnotationPlayTime(StationQueue $queueRow): DateTimeImmutable
    {
        $now = Time::nowUtc();
        $expectedPlayTime = $queueRow->timestamp_played;

        return ($expectedPlayTime !== null && $expectedPlayTime > $now)
            ? $expectedPlayTime
            : $now;
    }
}
