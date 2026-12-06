<?php

declare(strict_types=1);

namespace App\Radio\AutoDJ;

use App\Cache\QueueLogCache;
use App\Container\EntityManagerAwareTrait;
use App\Container\LoggerAwareTrait;
use App\Entity\Repository\StationPlaylistMediaRepository;
use App\Entity\Repository\StationQueueRepository;
use App\Entity\Station;
use App\Entity\StationQueue;
use App\Event\Radio\BuildQueue;
use App\Utilities\Time;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Monolog\Handler\TestHandler;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LogLevel;

/**
 * Public methods related to the AutoDJ Queue process.
 */
final class Queue
{
    use LoggerAwareTrait;
    use EntityManagerAwareTrait;

    public function __construct(
        private readonly EventDispatcherInterface $dispatcher,
        private readonly StationQueueRepository $queueRepo,
        private readonly StationPlaylistMediaRepository $spmRepo,
        private readonly Scheduler $scheduler,
        private readonly QueueLogCache $queueLogCache
    ) {
    }

    public function buildQueue(Station $station): void
    {
        // Early-fail if the station is disabled.
        if (!$station->supportsAutoDjQueue()) {
            $this->logger->info('Cannot build queue: station does not support AutoDJ queue.');
            return;
        }

        // Adjust "expectedCueTime" time from current queue.
        $expectedCueTime = Time::nowUtc();

        // Get expected play time of each item.
        $currentSong = $station->current_song;
        if (null !== $currentSong) {
            $expectedPlayTime = $this->addDurationToTime(
                $station,
                $currentSong->timestamp_start,
                $currentSong->duration
            );

            if ($expectedPlayTime < $expectedCueTime) {
                $expectedPlayTime = $expectedCueTime;
            }
        } else {
            $expectedPlayTime = $expectedCueTime;
        }

        $maxQueueLength = max($station->backend_config->autodj_queue_length, 2);

        $upcomingQueue = $this->queueRepo->getUnplayedQueue($station);

        $lastSongId = null;
        $queueLength = 0;

        // Once a track picked from a schedule window is playing or queued,
        // later rows are checked as if that window has started
        $scheduleWindowStart = Time::toNullableUtcCarbonImmutable($currentSong?->timestamp_schedule_start);

        foreach ($upcomingQueue as $queueRow) {
            if ($queueRow->sent_to_autodj) {
                $expectedCueTime = $this->addDurationToTime(
                    $station,
                    $queueRow->timestamp_cued,
                    $queueRow->duration
                );

                if (0 === $queueLength) {
                    $queueLength = 1;
                }
            } else {
                $scheduleCheckTime = $this->getScheduleCheckTime(
                    $this->scheduler->applyScheduleStartTolerance($station, $expectedPlayTime),
                    $scheduleWindowStart
                );

                if (!$this->isQueueRowStillValid($queueRow, $scheduleCheckTime)) {
                    $this->restorePlaylistQueueSlot($queueRow);
                    $this->em->remove($queueRow);
                    continue;
                }

                $queueRow->timestamp_cued = $expectedCueTime;
                $expectedCueTime = $this->addDurationToTime($station, $expectedCueTime, $queueRow->duration);

                // Only append to queue length for uncued songs.
                $queueLength++;
            }

            $queueRow->timestamp_played = $expectedPlayTime;
            $this->em->persist($queueRow);

            $expectedPlayTime = $this->addDurationToTime($station, $expectedPlayTime, $queueRow->duration);

            $lastSongId = $queueRow->song_id;

            $scheduleWindowStart = $this->getLatestScheduleWindowStartOf(
                $scheduleWindowStart,
                $queueRow->timestamp_schedule_start
            );
        }

        $this->em->flush();

        // Build the remainder of the queue.
        while ($queueLength < $maxQueueLength) {
            $this->logger->debug(
                'Adding to station queue.',
                [
                    'now' => (string)$expectedPlayTime,
                ]
            );

            $toleratedPlayTime = $this->scheduler->applyScheduleStartTolerance(
                $station,
                $expectedPlayTime
            );

            $expectedPlayTimeForSchedule = $this->getScheduleCheckTime($toleratedPlayTime, $scheduleWindowStart);

            // Push another test handler specifically for this one queue task.
            $testHandler = new TestHandler(LogLevel::DEBUG, true);
            $this->logger->pushHandler($testHandler);

            if (!$toleratedPlayTime->equalTo($expectedPlayTime)) {
                $toleranceSeconds = Scheduler::SCHEDULE_START_TOLERANCE_SECONDS;
                $this->logger->debug(
                    "Checking schedules {$toleranceSeconds}s after expected play time as a schedule starts by then.",
                    [
                        'expected_play_time' => (string) $expectedPlayTime,
                        'schedule_check_time' => (string) $toleratedPlayTime,
                    ]
                );
            }

            if (!$expectedPlayTimeForSchedule->equalTo($toleratedPlayTime)) {
                $this->logger->debug(
                    'Checking schedules at the window start a playing or queued track was picked in.',
                    [
                        'expected_play_time' => (string) $expectedPlayTime,
                        'schedule_check_time' => (string) $expectedPlayTimeForSchedule,
                    ]
                );
            }

            $event = new BuildQueue(
                $station,
                $expectedCueTime,
                $expectedPlayTimeForSchedule,
                $lastSongId
            );

            try {
                $this->dispatcher->dispatch($event);
            } finally {
                $this->logger->popHandler();
            }

            $nextSongs = $event->getNextSongs();

            if (empty($nextSongs)) {
                $this->em->flush();
                break;
            }

            foreach ($nextSongs as $queueRow) {
                $queueRow->timestamp_cued = $expectedCueTime;
                $queueRow->timestamp_played = $expectedPlayTime;
                $queueRow->updateVisibility();
                $this->em->persist($queueRow);
                $this->em->flush();

                $this->queueLogCache->setLog($queueRow, $testHandler->getRecords());

                $lastSongId = $queueRow->song_id;

                $scheduleWindowStart = $this->getLatestScheduleWindowStartOf(
                    $scheduleWindowStart,
                    $queueRow->timestamp_schedule_start
                );

                $expectedCueTime = $this->addDurationToTime(
                    $station,
                    $expectedCueTime,
                    $queueRow->duration
                );
                $expectedPlayTime = $this->addDurationToTime(
                    $station,
                    $expectedPlayTime,
                    $queueRow->duration
                );

                $queueLength++;
            }
        }
    }

    /**
     * @param Station $station
     * @return StationQueue[]|null
     */
    public function getInterruptingQueue(Station $station): ?array
    {
        // Early-fail if the station is disabled.
        if (!$station->supportsAutoDjQueue()) {
            $this->logger->notice('Cannot build queue: station does not support AutoDJ queue.');
            return null;
        }

        $tzObject = $station->getTimezoneObject();
        $expectedPlayTime = CarbonImmutable::now($tzObject);

        $this->logger->debug(
            'Fetching interrupting queue.',
            [
                'now' => (string)$expectedPlayTime,
            ]
        );

        // Push another test handler specifically for this one queue task.
        $testHandler = new TestHandler(LogLevel::DEBUG, true);
        $this->logger->pushHandler($testHandler);

        $event = new BuildQueue(
            $station,
            $expectedPlayTime,
            $expectedPlayTime,
            null,
            true
        );

        try {
            $this->dispatcher->dispatch($event);
        } finally {
            $this->logger->popHandler();
        }

        $nextSongs = $event->getNextSongs();

        if (empty($nextSongs)) {
            $this->em->flush();
            return null;
        }

        foreach ($nextSongs as $queueRow) {
            $queueRow->is_played = true;
            $queueRow->timestamp_cued = $expectedPlayTime;
            $queueRow->timestamp_played = $expectedPlayTime;
            $queueRow->updateVisibility();

            $this->em->persist($queueRow);
            $this->em->flush();

            $this->queueLogCache->setLog($queueRow, $testHandler->getRecords());

            $expectedPlayTime = $this->addDurationToTime(
                $station,
                $expectedPlayTime,
                $queueRow->duration
            );
        }

        return $nextSongs;
    }

    private function addDurationToTime(
        Station $station,
        DateTimeInterface $now,
        ?float $duration
    ): CarbonImmutable {
        $duration ??= 1;

        $startNext = $station->backend_config->getCrossfadeDuration();

        $now = CarbonImmutable::instance($now)->addSeconds($duration);
        return ($duration >= $startNext)
            ? $now->subMilliseconds((int)($startNext * 1000))
            : $now;
    }

    private function getScheduleCheckTime(
        CarbonImmutable $toleratedPlayTime,
        ?CarbonImmutable $scheduleWindowStart
    ): CarbonImmutable {
        return ($scheduleWindowStart === null)
            ? $toleratedPlayTime
            : $toleratedPlayTime->max($scheduleWindowStart);
    }

    private function getLatestScheduleWindowStartOf(
        ?CarbonImmutable $scheduleWindowStart,
        ?DateTimeInterface $rowScheduleWindowStart
    ): ?CarbonImmutable {
        $rowScheduleWindowStart = Time::toNullableUtcCarbonImmutable($rowScheduleWindowStart);

        return match (true) {
            $rowScheduleWindowStart === null => $scheduleWindowStart,
            $scheduleWindowStart === null => $rowScheduleWindowStart,
            default => $scheduleWindowStart->max($rowScheduleWindowStart),
        };
    }

    private function isQueueRowStillValid(
        StationQueue $queueRow,
        CarbonImmutable $scheduleCheckTime
    ): bool {
        $playlist = $queueRow->playlist;
        if (null === $playlist) {
            return true;
        }

        if (!$playlist->is_enabled) {
            return false;
        }

        // Intentionally only checking the playlists own schedule, a standalone queued group member
        // row is not removed when a group schedule window starts mid-queue.
        return $this->scheduler->isPlaylistScheduledToPlayNow(
            $playlist,
            $scheduleCheckTime,
            excludeSpecialRules: true
        );
    }

    /**
     * Re-queue the playlist media of a queue row that is dropped before it played.
     */
    private function restorePlaylistQueueSlot(StationQueue $queueRow): void
    {
        $playlist = $queueRow->playlist;
        $media = $queueRow->media;

        if ($playlist === null || $media === null) {
            return;
        }

        $spm = $this->spmRepo->findByPlaylistAndMedia($playlist, $media);

        if ($spm !== null) {
            $spm->is_queued = true;
            $this->em->persist($spm);
        }
    }
}
