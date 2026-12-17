<?php

declare(strict_types=1);

namespace App\Radio\AutoDJ;

use App\Container\EntityManagerAwareTrait;
use App\Container\LoggerAwareTrait;
use App\Entity\Enums\PlaylistGroupAllowedRequests;
use App\Entity\Enums\PlaylistOrders;
use App\Entity\Enums\PlaylistSources;
use App\Entity\Enums\PlaylistTypes;
use App\Entity\Repository\StationPlaylistMediaRepository;
use App\Entity\Repository\StationPlaylistRepository;
use App\Entity\Repository\StationQueueRepository;
use App\Entity\Station;
use App\Entity\StationPlaylist;
use App\Entity\StationPlaylistGroup;
use App\Entity\StationSchedule;
use App\Entity\StationStreamer;
use App\Utilities\DateRange;
use App\Utilities\Time;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\Common\Collections\Collection;
use Monolog\LogRecord;

final class Scheduler
{
    use LoggerAwareTrait;
    use EntityManagerAwareTrait;

    public const int SCHEDULE_START_TOLERANCE_SECONDS = 15;

    public function __construct(
        private readonly StationPlaylistRepository $spRepo,
        private readonly StationPlaylistMediaRepository $spmRepo,
        private readonly StationQueueRepository $queueRepo,
        private readonly PlaylistQueueResetter $queueResetter
    ) {
    }

    public function shouldPlaylistPlayNow(
        StationPlaylist $playlist,
        ?DateTimeImmutable $now = null,
        bool $standalone = false
    ): bool {
        $this->logger->pushProcessor(
            function (LogRecord $record) use ($playlist) {
                $record->extra['playlist'] = [
                    'id' => $playlist->id,
                    'name' => $playlist->name,
                ];
                return $record;
            }
        );

        $now ??= Time::nowUtc();

        if (!$this->isPlaylistScheduledToPlayNow($playlist, $now, standalone: $standalone)) {
            $this->logger->debug('Playlist is not scheduled to play now.');
            $this->logger->popProcessor();
            return false;
        }

        $shouldPlay = true;

        switch ($playlist->type) {
            case PlaylistTypes::OncePerHour:
                $shouldPlay = $this->shouldPlaylistPlayNowPerHour($playlist, $now);

                $this->logger->debug(
                    sprintf(
                        'Once-per-hour playlist %s been played yet this hour.',
                        $shouldPlay ? 'HAS NOT' : 'HAS'
                    )
                );
                break;

            case PlaylistTypes::OncePerXSongs:
                $playPerSongs = $playlist->play_per_songs;
                $shouldPlay = !$this->queueRepo->isPlaylistRecentlyPlayed($playlist, $playPerSongs);

                $this->logger->debug(
                    sprintf(
                        'Once-per-X-songs playlist %s been played within the last %d song(s).',
                        $shouldPlay ? 'HAS NOT' : 'HAS',
                        $playPerSongs
                    )
                );
                break;

            case PlaylistTypes::OncePerXMinutes:
                $playPerMinutes = $playlist->play_per_minutes;
                $shouldPlay = !$this->wasPlaylistPlayedInLastXMinutes($playlist, $now, $playPerMinutes);

                $this->logger->debug(
                    sprintf(
                        'Once-per-X-minutes playlist %s been played within the last %d minute(s).',
                        $shouldPlay ? 'HAS NOT' : 'HAS',
                        $playPerMinutes
                    )
                );
                break;

            case PlaylistTypes::Advanced:
                $this->logger->debug('Playlist is "Advanced" type and is not managed by the AutoDJ.');
                $shouldPlay = false;
                break;

            case PlaylistTypes::Standard:
                break;
        }

        $this->logger->popProcessor();
        return $shouldPlay;
    }

    /**
     * @param bool $standalone Only count a group member's standalone schedule items, and only while no ancestor
     *                         group's schedule covers it.
     */
    public function isPlaylistScheduledToPlayNow(
        StationPlaylist $playlist,
        DateTimeImmutable $now,
        bool $excludeSpecialRules = false,
        bool $standalone = false
    ): bool {
        if ($standalone && $playlist->playlist_groups->count() > 0) {
            return $this->isMemberScheduledToPlayStandaloneNow($playlist, $now, $excludeSpecialRules);
        }

        $scheduleItems = $playlist->schedule_items;

        if (0 === $scheduleItems->count()) {
            $this->logger->debug('Playlist has no schedule items; skipping schedule time check.');
            return true;
        }

        $stationTz = $playlist->station->getTimezoneObject();

        $scheduleItem = $this->getActiveScheduleFromCollection(
            $scheduleItems,
            $stationTz,
            $now,
            $excludeSpecialRules
        );

        return null !== $scheduleItem;
    }

    /**
     * Liquidsoap can change tracks a few seconds before the expected play time.
     */
    public function applyScheduleStartTolerance(
        Station $station,
        DateTimeImmutable $expectedPlayTime
    ): CarbonImmutable {
        $expectedPlayTime = CarbonImmutable::instance($expectedPlayTime);
        $toleratedPlayTime = $expectedPlayTime->addSeconds(self::SCHEDULE_START_TOLERANCE_SECONDS);
        $stationTz = $station->getTimezoneObject();

        return $this->isScheduleStartingBetween(
            $station->playlists,
            $stationTz,
            $expectedPlayTime,
            $toleratedPlayTime
        ) ? $toleratedPlayTime : $expectedPlayTime;
    }

    /**
     * Applies the start tolerance only if one of the playlist's own schedule windows starts within it.
     */
    public function applyPlaylistScheduleStartTolerance(
        StationPlaylist $playlist,
        DateTimeImmutable $expectedPlayTime
    ): CarbonImmutable {
        $expectedPlayTime = CarbonImmutable::instance($expectedPlayTime);
        $toleratedPlayTime = $expectedPlayTime->addSeconds(self::SCHEDULE_START_TOLERANCE_SECONDS);
        $stationTz = $playlist->station->getTimezoneObject();

        return $this->isScheduleStartingBetween([$playlist], $stationTz, $expectedPlayTime, $toleratedPlayTime)
            ? $toleratedPlayTime
            : $expectedPlayTime;
    }

    /**
     * Determine whether a playlist that is a member of one or more groups is covered by an
     * enabled ancestor-group chain whose schedule is active at the given instant. While covered, the
     * playlist plays via its group and is suppressed from the general rotation.
     */
    public function isPlaylistCoveredByGroupScheduleAt(
        StationPlaylist $playlist,
        DateTimeImmutable $now
    ): bool {
        if ($playlist->playlist_groups->count() === 0) {
            return false;
        }

        foreach ($playlist->playlist_groups as $spg) {
            if ($this->isGroupChainActiveAt($spg->playlist_group, $now)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether an ancestor-group chain covers the entire given window, i.e. the
     * playlist plays via its group for the whole of this schedule event. Partially
     * covered windows report false.
     */
    public function isPlaylistFullyCoveredByGroupSchedule(
        StationPlaylist $playlist,
        DateRange $window
    ): bool {
        return $this->isPlaylistCoveredByGroupScheduleAt($playlist, $window->start)
            && $this->isPlaylistCoveredByGroupScheduleAt($playlist, $window->end->subSecond());
    }

    /**
     * Walk up one membership chain and return whether every group in it is enabled and
     * schedule-active at the given instant. Groups without schedule items count as always
     * active, the same as any playlist without a schedule.
     *
     * @param int[] $visitedIdsInChain
     */
    private function isGroupChainActiveAt(
        StationPlaylist $group,
        DateTimeImmutable $now,
        array $visitedIdsInChain = []
    ): bool {
        if (!$group->is_enabled || in_array($group->id, $visitedIdsInChain, true)) {
            return false;
        }

        $visitedIdsInChain[] = $group->id;

        // Using "excludeSpecialRules" to prevent resetting queues as side effect & suppressing mid-window
        if (!$this->isPlaylistScheduledToPlayNow($group, $now, excludeSpecialRules: true)) {
            return false;
        }

        if ($group->playlist_groups->count() === 0) {
            return true;
        }

        foreach ($group->playlist_groups as $spg) {
            if ($this->isGroupChainActiveAt($spg->playlist_group, $now, $visitedIdsInChain)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Only checks schedule windows.
     *
     * @return StationPlaylist[]
     */
    public function getRequestablePlaylists(
        Station $station,
        DateTimeImmutable $now
    ): array {
        $requestablePlaylistsInSchedule = array_values(array_filter(
            $station->playlists->toArray(),
            fn(StationPlaylist $playlist): bool => $playlist->isRequestable()
                && $this->isPlaylistScheduledToPlayNow($playlist, $now, excludeSpecialRules: true)
        ));

        // If requests only play through Request Queue playlists, groups don't matter.
        if ($station->requests_only_via_playlists) {
            return $requestablePlaylistsInSchedule;
        }

        $playableRequestQueuePlaylists = array_filter(
            $station->playlists->toArray(),
            fn(StationPlaylist $playlist): bool => $playlist->source === PlaylistSources::Requests
                && $playlist->isPlayable()
                && $this->isPlaylistScheduledToPlayNow($playlist, $now, excludeSpecialRules: true)
                && $this->isPlaylistReachableInHierarchy($playlist, $now, scheduleOnly: true)
        );

        // Request Queue playlists play requests for any track, regardless of groups
        if (
            array_any(
                $playableRequestQueuePlaylists,
                fn(StationPlaylist $playlist): bool => $this->canRequestQueuePlaylistTakeRequestsNow($playlist, $now)
            )
        ) {
            return $requestablePlaylistsInSchedule;
        }

        // If "none" slots or scheduled playlists hold all of them back, no request can play
        if ($playableRequestQueuePlaylists !== []) {
            return [];
        }

        // While a schedule item blocks the global queue, no request can play either
        if ($this->isGlobalRequestQueueBlockedBySchedule($station, $now, scheduleOnly: true)) {
            return [];
        }

        // Scheduled groups playing on their own only let the global queue play requests their slots permit
        $standaloneScheduledGroups = array_filter(
            $station->playlists->toArray(),
            fn(StationPlaylist $playlist): bool => $playlist->source === PlaylistSources::Playlists
                && $playlist->type === PlaylistTypes::Standard
                && $playlist->is_enabled
                && $playlist->schedule_items->count() > 0
                && $this->isPlaylistScheduledToPlayNow($playlist, $now, excludeSpecialRules: true, standalone: true)
        );

        return array_values(array_filter(
            $requestablePlaylistsInSchedule,
            fn(StationPlaylist $playlist): bool => $this->canPlaylistTakeRequestsThroughGroupsNow($playlist, $now)
                && array_all(
                    $standaloneScheduledGroups,
                    fn(StationPlaylist $group): bool => $this->doesGroupPermitRequestsFor($group, $playlist, $now)
                )
        ));
    }

    private function canPlaylistTakeRequestsThroughGroupsNow(
        StationPlaylist $playlist,
        DateTimeImmutable $now
    ): bool {
        return $this->isPlaylistReachableInHierarchy($playlist, $now, scheduleOnly: true)
            && !$this->areRequestsBlockedByAncestors($playlist, $now, scheduleOnly: true);
    }

    /**
     * @param int[] $visitedIds
     */
    private function doesGroupPermitRequestsFor(
        StationPlaylist $group,
        StationPlaylist $playlist,
        DateTimeImmutable $now,
        array $visitedIds = []
    ): bool {
        $visitedIds[] = $group->id;

        $slots = [];
        foreach ($group->playlists as $slot) {
            $member = $slot->playlist;

            if (!$member->is_enabled || in_array($member->id, $visitedIds, true)) {
                continue;
            }

            if ($member->type === PlaylistTypes::Advanced) {
                continue;
            }

            if (
                $group->order === PlaylistOrders::Random
                && $member->type !== PlaylistTypes::Standard
            ) {
                continue;
            }

            if (!$this->isPlaylistScheduledToPlayNow($member, $now, excludeSpecialRules: true)) {
                continue;
            }

            $slots[] = $slot;
        }

        $doesSlotPermit = fn(StationPlaylistGroup $slot): bool => $this->doesSlotPermitRequestsFor(
            $slot,
            $playlist,
            $now,
            $visitedIds
        );

        // Random groups can play any member next, so every slot has to permit the playlist
        // Sequential and shuffle groups play every member in turn, so one slot that permits it is enough
        return $group->order === PlaylistOrders::Random
            ? array_all($slots, $doesSlotPermit)
            : $slots === [] || array_any($slots, $doesSlotPermit);
    }

    /**
     * @param int[] $visitedIds
     */
    private function doesSlotPermitRequestsFor(
        StationPlaylistGroup $slot,
        StationPlaylist $playlist,
        DateTimeImmutable $now,
        array $visitedIds
    ): bool {
        $isPermitted = match ($slot->allowed_requests) {
            PlaylistGroupAllowedRequests::Any => true,
            PlaylistGroupAllowedRequests::Playlist => $this->isPlaylistOrNestedMemberOf($playlist, $slot->playlist),
            PlaylistGroupAllowedRequests::None => false,
        };

        if (!$isPermitted || $slot->playlist->source !== PlaylistSources::Playlists) {
            return $isPermitted;
        }

        // A nested group has to permit it through its own slots as well
        return $this->doesGroupPermitRequestsFor($slot->playlist, $playlist, $now, $visitedIds);
    }

    /**
     * @param int[] $visitedIds
     */
    private function isPlaylistOrNestedMemberOf(
        StationPlaylist $playlist,
        StationPlaylist $ancestor,
        array $visitedIds = []
    ): bool {
        if ($playlist->id === $ancestor->id) {
            return true;
        }

        if (in_array($playlist->id, $visitedIds, true)) {
            return false;
        }

        $visitedIds[] = $playlist->id;

        return array_any(
            $playlist->playlist_groups->toArray(),
            fn(StationPlaylistGroup $membership): bool => $this->isPlaylistOrNestedMemberOf(
                $membership->playlist_group,
                $ancestor,
                $visitedIds
            )
        );
    }

    private function canRequestQueuePlaylistTakeRequestsNow(
        StationPlaylist $playlist,
        DateTimeImmutable $now
    ): bool {
        return !$this->areRequestsBlockedByAncestors($playlist, $now, scheduleOnly: true)
            && $this->isReachableUpToTopLevel($playlist, $now, scheduleOnly: true, checkRotationPriority: true);
    }

    /**
     * General rotation plays scheduled Standard playlists before unscheduled ones.
     */
    private function isHeldBackByStandaloneScheduledPlaylists(
        StationPlaylist $topLevelPlaylist,
        DateTimeImmutable $now
    ): bool {
        if (
            $topLevelPlaylist->type !== PlaylistTypes::Standard
            || $topLevelPlaylist->schedule_items->count() > 0
        ) {
            return false;
        }

        return array_any(
            $topLevelPlaylist->station->playlists->toArray(),
            fn(StationPlaylist $playlist): bool => $playlist->type === PlaylistTypes::Standard
                && $playlist->schedule_items->count() > 0
                && $playlist->isPlayable()
                && $this->isPlaylistScheduledToPlayNow($playlist, $now, excludeSpecialRules: true, standalone: true)
        );
    }

    /**
     * @param bool $scheduleOnly Only check schedule windows
     */
    public function isGlobalRequestQueueBlockedBySchedule(
        Station $station,
        DateTimeImmutable $now,
        bool $scheduleOnly = false
    ): bool {
        foreach ($station->playlists as $playlist) {
            if (!$playlist->is_enabled) {
                continue;
            }

            foreach ($playlist->schedule_items as $scheduleItem) {
                if (!$scheduleItem->prevent_requests) {
                    continue;
                }

                if (
                    !$this->shouldSchedulePlayNow(
                        $scheduleItem,
                        $station->getTimezoneObject(),
                        $now,
                        excludeSpecialRules: true
                    )
                ) {
                    continue;
                }

                if (
                    $scheduleItem->play_only_via_groups
                    && !$this->isPlaylistReachableInHierarchy($playlist, $now, $scheduleOnly)
                ) {
                    continue;
                }

                $this->logger->debug(sprintf(
                    'Schedule item on playlist "%s" is blocking the global request queue.',
                    $playlist->name
                ));

                return true;
            }
        }

        return false;
    }

    /**
     * Walk up from a playlist through its group memberships to check it can actually play now.
     *
     * It's reachable if one of these is true:
     * - it is a top-level playlist
     * - it plays on its own through a standalone schedule item
     * - it is a member of a playable group inside its schedule window that is reachable itself
     *
     * A group between its interval plays (once per X songs / minutes / hour) counts as reachable,
     * so requests wait for the group's next play instead of going through the global queue.
     *
     * @param bool $scheduleOnly Only check schedule windows
     */
    public function isPlaylistReachableInHierarchy(
        StationPlaylist $playlist,
        DateTimeImmutable $now,
        bool $scheduleOnly = false
    ): bool {
        return $this->isReachableUpToTopLevel($playlist, $now, $scheduleOnly, checkRotationPriority: false);
    }

    /**
     * @param bool $scheduleOnly Only check schedule windows
     * @param bool $checkRotationPriority Also check that no scheduled playlist takes priority over the top-level one
     * @param int[] $visitedIds
     */
    private function isReachableUpToTopLevel(
        StationPlaylist $playlist,
        DateTimeImmutable $now,
        bool $scheduleOnly,
        bool $checkRotationPriority,
        array $visitedIds = []
    ): bool {
        if ($playlist->playlist_groups->count() === 0) {
            return !$checkRotationPriority || !$this->isHeldBackByStandaloneScheduledPlaylists($playlist, $now);
        }

        // Members play on their own through standalone schedule items while no ancestor group's schedule covers them
        if (
            $this->isPlaylistScheduledToPlayNow(
                $playlist,
                $now,
                excludeSpecialRules: $scheduleOnly,
                standalone: true
            )
        ) {
            return true;
        }

        $visitedIds[] = $playlist->id;

        foreach ($playlist->playlist_groups as $membership) {
            $group = $membership->playlist_group;

            if (
                in_array($group->id, $visitedIds, true)
                || !$group->isPlayable()
                || !$this->isPlaylistScheduledToPlayNow($group, $now, excludeSpecialRules: $scheduleOnly)
            ) {
                continue;
            }

            if ($this->isReachableUpToTopLevel($group, $now, $scheduleOnly, $checkRotationPriority, $visitedIds)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Walk up from a playlist through its group memberships, to check allowed_requests.
     *
     * A none slot only blocks while its group is enabled and can play now:
     * - on its own, through a standalone schedule item while no parent's schedule covers it
     * - through enabled groups up to a scheduled top-level group that is active
     *
     * Unscheduled top-level groups don't count, so an unscheduled playlist can't block the whole station.
     *
     * @param bool $scheduleOnly Only check schedule windows
     */
    public function areRequestsBlockedByAncestors(
        StationPlaylist $playlist,
        DateTimeImmutable $now,
        bool $scheduleOnly = false
    ): bool {
        foreach ($playlist->playlist_groups as $membership) {
            // A merged block isn't due anymore after its first track, so interval rules don't count here
            if (!$this->canGroupPlayNow($membership->playlist_group, $now, scheduleOnly: true)) {
                continue;
            }

            if (
                $membership->allowed_requests === PlaylistGroupAllowedRequests::None
                && $this->canGroupPlayNow($membership->playlist_group, $now, $scheduleOnly)
            ) {
                $this->logger->debug(sprintf(
                    'Requests blocked for "%s", ancestor group membership has allowed_requests=none.',
                    $playlist->name
                ));
                return true;
            }

            if ($this->areRequestsBlockedByAncestors($membership->playlist_group, $now, $scheduleOnly)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Walk up from a group and return whether it can play now, on its own or through a chain of
     * enabled parents up to a scheduled top-level group.
     *
     * @param bool $scheduleOnly Only check schedule windows
     * @param int[] $visitedIds
     */
    private function canGroupPlayNow(
        StationPlaylist $group,
        DateTimeImmutable $now,
        bool $scheduleOnly,
        array $visitedIds = []
    ): bool {
        if (!$group->is_enabled || in_array($group->id, $visitedIds, true)) {
            return false;
        }

        // Parents skip a group that can't play now, so it doesn't play through them either
        if (
            $scheduleOnly
                ? !$this->isPlaylistScheduledToPlayNow($group, $now, excludeSpecialRules: true)
                : !$this->shouldPlaylistPlayNow($group, $now)
        ) {
            return false;
        }

        // A scheduled top-level group that passed the check above is inside its schedule window
        if ($group->playlist_groups->count() === 0) {
            return $group->schedule_items->count() > 0;
        }

        // Groups play on their own through standalone schedule items while no parent's schedule covers them
        if ($this->isPlaylistScheduledToPlayNow($group, $now, excludeSpecialRules: $scheduleOnly, standalone: true)) {
            return true;
        }

        $visitedIds[] = $group->id;

        foreach ($group->playlist_groups as $parentMembership) {
            if ($this->canGroupPlayNow($parentMembership->playlist_group, $now, $scheduleOnly, $visitedIds)) {
                return true;
            }
        }

        return false;
    }

    private function shouldPlaylistPlayNowPerHour(
        StationPlaylist $playlist,
        DateTimeImmutable $now
    ): bool {
        $now = CarbonImmutable::instance($now);

        $currentMinute = $now->minute;
        $targetMinute = $playlist->play_per_hour_minute;

        if ($currentMinute < $targetMinute) {
            $targetTime = $now->subHour()->minute($targetMinute);
        } else {
            $targetTime = $now->minute($targetMinute);
        }

        $playlistDiff = $targetTime->diffInMinutes($now);

        if ($playlistDiff < 0 || $playlistDiff > 15) {
            return false;
        }

        return !$this->wasPlaylistPlayedInLastXMinutes($playlist, $now, 30);
    }

    private function wasPlaylistPlayedInLastXMinutes(
        StationPlaylist $playlist,
        DateTimeImmutable $now,
        int $minutes
    ): bool {
        $playedAt = $playlist->played_at;
        if (null === $playedAt) {
            return false;
        }

        return CarbonImmutable::instance($now)
            ->subMinutes($minutes)
            ->isBefore($playedAt);
    }

    /**
     * Get the duration of scheduled play time in seconds (used for remote URLs of indeterminate length).
     *
     * @param StationPlaylist $playlist
     */
    public function getPlaylistScheduleDuration(StationPlaylist $playlist): int
    {
        $stationTz = $playlist->station->getTimezoneObject();
        $now = CarbonImmutable::now($stationTz);

        $scheduleItem = $this->getActiveScheduleFromCollection(
            $playlist->schedule_items,
            $stationTz,
            $now
        );

        return $scheduleItem instanceof StationSchedule
            ? $scheduleItem->getDuration($stationTz)
            : 0;
    }

    public function isPlaylistScheduledToLoopOnceAt(
        StationPlaylist $playlist,
        DateTimeImmutable $now
    ): bool {
        if ($playlist->schedule_items->count() === 0) {
            return false;
        }

        // Using "excludeSpecialRules" to prevent resetting queues as side effect of this check
        $scheduleItem = $this->getActiveScheduleFromCollection(
            $playlist->schedule_items,
            $playlist->station->getTimezoneObject(),
            $now,
            excludeSpecialRules: true
        );

        return $scheduleItem->loop_once ?? false;
    }

    public function canStreamerStreamNow(
        StationStreamer $streamer,
        ?DateTimeImmutable $now = null
    ): bool {
        if (!$streamer->enforce_schedule) {
            return true;
        }

        $stationTz = $streamer->station->getTimezoneObject();

        $scheduleItem = $this->getActiveScheduleFromCollection(
            $streamer->schedule_items,
            $stationTz,
            $now
        );

        return null !== $scheduleItem;
    }

    /**
     * @param Collection<int, StationSchedule> $scheduleItems
     * @param DateTimeZone $tz
     * @param DateTimeImmutable|null $now
     * @param bool $excludeSpecialRules
     * @return StationSchedule|null
     */
    private function getActiveScheduleFromCollection(
        Collection $scheduleItems,
        DateTimeZone $tz,
        ?DateTimeImmutable $now = null,
        bool $excludeSpecialRules = false
    ): ?StationSchedule {
        $now = Time::nowInTimezone($tz, $now);

        if ($scheduleItems->count() > 0) {
            foreach ($scheduleItems as $scheduleItem) {
                $scheduleName = (string)$scheduleItem;

                if ($this->shouldSchedulePlayNow($scheduleItem, $tz, $now, $excludeSpecialRules)) {
                    $this->logger->debug(
                        sprintf(
                            '%s - Should Play Now',
                            $scheduleName
                        )
                    );
                    return $scheduleItem;
                }

                $this->logger->debug(
                    sprintf(
                        '%s - Not Eligible to Play Now',
                        $scheduleName
                    )
                );
            }
        }
        return null;
    }

    public function shouldSchedulePlayNow(
        StationSchedule $schedule,
        DateTimeZone $tz,
        ?DateTimeImmutable $now = null,
        bool $excludeSpecialRules = false
    ): bool {
        $now = Time::nowInTimezone($tz, $now);

        return array_any(
            $this->getSchedulePeriods($schedule, $tz, $now),
            fn($dateRange) => $this->shouldPlayInSchedulePeriod($schedule, $dateRange, $now, $excludeSpecialRules)
        );
    }

    /**
     * Return the latest start of the given playlists' active schedule windows.
     * The playlists are only active together once all of them are.
     *
     * Returns null if none of them has an active schedule window.
     *
     * @param list<StationPlaylist> $playlists
     */
    public function getLatestActiveScheduleWindowStart(
        array $playlists,
        DateTimeImmutable $at
    ): ?CarbonImmutable {
        $latestWindowStart = null;

        foreach ($playlists as $playlist) {
            $windowStart = $this->getActiveScheduleWindowStart($playlist, $at);

            if (
                $windowStart !== null
                && ($latestWindowStart === null || $windowStart->greaterThan($latestWindowStart))
            ) {
                $latestWindowStart = $windowStart;
            }
        }

        return $latestWindowStart;
    }

    /**
     * Return the earliest start of the given playlist's active schedule windows.
     * The playlist is active as soon as one of them is.
     *
     * Returns null if it has no active schedule window.
     */
    private function getActiveScheduleWindowStart(
        StationPlaylist $playlist,
        DateTimeImmutable $at
    ): ?CarbonImmutable {
        $tz = $playlist->station->getTimezoneObject();
        $at = Time::nowInTimezone($tz, $at);

        $windowStart = null;

        foreach ($playlist->schedule_items as $scheduleItem) {
            foreach ($this->getSchedulePeriods($scheduleItem, $tz, $at) as $dateRange) {
                // Using "excludeSpecialRules" to prevent resetting queues as side effect of this check
                if (
                    $this->shouldPlayInSchedulePeriod($scheduleItem, $dateRange, $at, excludeSpecialRules: true)
                    && ($windowStart === null || $dateRange->start->lessThan($windowStart))
                ) {
                    $windowStart = $dateRange->start;
                }
            }
        }

        return $windowStart;
    }

    /**
     * @return DateRange[]
     */
    private function getSchedulePeriods(
        StationSchedule $schedule,
        DateTimeZone $tz,
        DateTimeImmutable $now
    ): array {
        $startTime = StationSchedule::getDateTime($schedule->start_time, $tz, $now);
        $endTime = StationSchedule::getDateTime($schedule->end_time, $tz, $now);

        $this->logger->debug('Checking to see whether schedule should play now.', [
            'startTime' => $startTime,
            'endTime' => $endTime,
        ]);

        /** @var DateRange[] $comparePeriods */
        $comparePeriods = [];

        if ($startTime->equalTo($endTime)) {
            // Create intervals for "play once" type dates.
            $comparePeriods[] = new DateRange(
                $startTime,
                $endTime->addMinutes(15)
            );
            $comparePeriods[] = new DateRange(
                $startTime->subDay(),
                $endTime->subDay()->addMinutes(15)
            );
            $comparePeriods[] = new DateRange(
                $startTime->addDay(),
                $endTime->addDay()->addMinutes(15)
            );
        } elseif ($startTime->greaterThan($endTime)) {
            // Create intervals for overnight playlists (one from yesterday to today, one from today to tomorrow).
            $comparePeriods[] = new DateRange(
                $startTime->subDay(),
                $endTime
            );
            $comparePeriods[] = new DateRange(
                $startTime,
                $endTime->addDay()
            );
        } else {
            $comparePeriods[] = new DateRange(
                $startTime,
                $endTime
            );
        }

        return $comparePeriods;
    }

    private function shouldPlayInSchedulePeriod(
        StationSchedule $schedule,
        DateRange $dateRange,
        DateTimeImmutable $now,
        bool $excludeSpecialRules = false
    ): bool {
        if (!$dateRange->contains($now)) {
            return false;
        }

        // Check day-of-week limitations.
        $dayToCheck = $dateRange->start->dayOfWeekIso;
        if (!$this->isScheduleScheduledToPlayToday($schedule, $dayToCheck)) {
            return false;
        }

        // Check start/end date limitations against the day this window starts.
        if (!$this->isScheduleDateInRange($schedule, $dateRange->start)) {
            $this->logger->debug('Schedule window start date is outside the configured date range.');
            return false;
        }

        // Check playlist special handling rules.
        $playlist = $schedule->playlist;
        if (null === $playlist) {
            return true;
        }

        // Skip the remaining checks if we're doing a "still scheduled to play" Queue check.
        if ($excludeSpecialRules) {
            return true;
        }

        // Handle "Play Single Track" advanced setting.
        if ($playlist->backendPlaySingleTrack()) {
            $playedAt = $playlist->played_at;

            if (null !== $playedAt && $dateRange->start->lessThanOrEqualTo($playedAt)) {
                return false;
            }
        }

        // Handle resetting before loop_once since it relies on queue state
        if ($schedule->reset_queue_at_start) {
            $this->resetQueueAtBlockStart($playlist, $dateRange, $schedule->reset_queue_recursive);
        }

        // Handle "Loop Once" schedule specification.
        if (
            $schedule->loop_once
            && !$this->shouldPlaylistLoopNow($schedule, $dateRange, CarbonImmutable::instance($now))
        ) {
            return false;
        }

        return true;
    }

    private function resetQueueAtBlockStart(
        StationPlaylist $playlist,
        DateRange $dateRange,
        bool $recursive
    ): void {
        if (!in_array($playlist->source, [PlaylistSources::Songs, PlaylistSources::Playlists], true)) {
            return;
        }

        // If playlist has been played in this window we shoudln't reset it again
        if ($dateRange->contains($playlist->played_at)) {
            return;
        }

        // One second before start so "queue_reset_at outside window" check still works after reset
        $resetAt = $dateRange->start->subSecond();

        if ($playlist->queue_reset_at !== null && $playlist->queue_reset_at >= $resetAt) {
            return;
        }

        $this->logger->debug(
            'Resetting playlist queue at schedule block start.',
            ['reset_at' => $resetAt]
        );

        if ($playlist->source === PlaylistSources::Songs) {
            $this->spmRepo->resetQueue($playlist, $resetAt);
        } elseif ($recursive) {
            $this->queueResetter->resetPlaylistGroupAndNestedMembers($playlist, $resetAt);
        } else {
            $this->spRepo->resetPlaylistGroupQueue($playlist, $resetAt);
        }
    }

    private function shouldPlaylistLoopNow(
        StationSchedule $schedule,
        DateRange $dateRange,
        CarbonImmutable $now
    ): bool {
        $this->logger->debug('Checking if playlist should loop now.');

        $playlist = $schedule->playlist;

        if (null === $playlist) {
            $this->logger->error('Attempting to check playlist loop status on a non-playlist-based schedule item.');
            return false;
        }

        $playlistPlayedAt = $playlist->played_at;

        $isQueueEmpty = (PlaylistSources::Playlists === $playlist->source)
            ? $this->spRepo->isPlaylistGroupQueueEmpty($playlist)
            : $this->spmRepo->isQueueEmpty($playlist);

        $hasCuedPlaylistMedia = (PlaylistSources::Playlists === $playlist->source)
            ? $this->queueRepo->hasCuedPlaylistGroupMedia($playlist)
            : $this->queueRepo->hasCuedPlaylistMedia($playlist);

        if (!$dateRange->contains($playlistPlayedAt)) {
            $this->logger->debug('Playlist was not played yet.');

            $isQueueFilled = (PlaylistSources::Playlists === $playlist->source)
                ? $this->spRepo->isPlaylistGroupQueueCompletelyFilled($playlist)
                : $this->spmRepo->isQueueCompletelyFilled($playlist);

            if ((!$isQueueFilled || $isQueueEmpty) && !$hasCuedPlaylistMedia) {
                $resetAt = $dateRange->start->subSecond();

                $this->logger->debug('Resetting playlist queue with now override', [$resetAt]);

                if (PlaylistSources::Playlists === $playlist->source) {
                    $this->spRepo->resetPlaylistGroupQueue($playlist, $resetAt);
                } else {
                    $this->spmRepo->resetQueue($playlist, $resetAt);
                }

                $isQueueEmpty = false;
            }
        } elseif ($isQueueEmpty && !$hasCuedPlaylistMedia) {
            $this->logger->debug('Resetting playlist queue.');

            if (PlaylistSources::Playlists === $playlist->source) {
                $this->spRepo->resetPlaylistGroupQueue($playlist, $now);
            } else {
                $this->spmRepo->resetQueue($playlist, $now);
            }

            $isQueueEmpty = false;
        }

        $playlist = $this->em->refetch($playlist);

        $playlistQueueResetAt = $playlist->queue_reset_at;

        if (!$isQueueEmpty && !$dateRange->contains($playlistQueueResetAt)) {
            $this->logger->debug('Playlist should loop.');
            return true;
        }

        $this->logger->debug('Playlist should NOT loop.');
        return false;
    }

    /**
     * Return the time windows of a schedule entity that overlap the given date range.
     *
     * Start/end dates and selected days apply to the day a window starts.
     *
     * Note: This function is timezone-sensitive and thus requires an explicit TZ be provided. This is
     * normally the station's timezone.
     *
     * @return DateRange[]
     */
    public function getScheduleWindowsInRange(
        StationSchedule $schedule,
        DateTimeZone $tz,
        DateRange $dateRange
    ): array {
        $windows = [];

        // Start one day early to include overnight windows that run into the date range.
        $firstDay = $dateRange->start->setTimezone($tz)->subDay()->startOf('day');
        $lastDay = $dateRange->end->setTimezone($tz)->endOf('day');

        for ($day = $firstDay; $day <= $lastDay; $day = $day->addDay()) {
            if (
                !$this->isScheduleDateInRange($schedule, $day)
                || !$this->isScheduleScheduledToPlayToday($schedule, $day->dayOfWeekIso)
            ) {
                continue;
            }

            $start = StationSchedule::getDateTime($schedule->start_time, $tz, $day);
            $end = StationSchedule::getDateTime($schedule->end_time, $tz, $day);

            // Overnight windows end on the following day.
            if ($end < $start) {
                $end = $end->addDay();
            }

            $window = new DateRange($start, $end);
            if ($window->isWithin($dateRange)) {
                $windows[] = $window;
            }
        }

        return $windows;
    }

    /**
     * Given the day a schedule window starts, return whether the schedule's
     * start/end date range (if any) permits a window starting on that day.
     */
    public function isScheduleDateInRange(
        StationSchedule $schedule,
        DateTimeImmutable $windowStart
    ): bool {
        $dateToCheck = $windowStart->format('Y-m-d');

        $startDate = $schedule->start_date;
        if (!empty($startDate) && $dateToCheck < $startDate) {
            return false;
        }

        $endDate = $schedule->end_date;
        if (!empty($endDate) && $dateToCheck > $endDate) {
            return false;
        }

        return true;
    }

    /**
     * Given an ISO-8601 date, return if the playlist can be played on that day.
     *
     * @param StationSchedule $schedule
     * @param int $dayToCheck ISO-8601 date (1 for Monday, 7 for Sunday)
     * @return bool
     */
    public function isScheduleScheduledToPlayToday(
        StationSchedule $schedule,
        int $dayToCheck
    ): bool {
        $playOnceDays = $schedule->days;
        return empty($playOnceDays)
            || in_array($dayToCheck, $playOnceDays, true);
    }

    /**
     * A schedule-active ancestor group takes precedence over the member's own schedule items.
     */
    private function isMemberScheduledToPlayStandaloneNow(
        StationPlaylist $member,
        DateTimeImmutable $now,
        bool $excludeSpecialRules
    ): bool {
        if ($this->isPlaylistCoveredByGroupScheduleAt($member, $now)) {
            $this->logger->debug('Playlist plays via its playlist group now instead of on its own.');
            return false;
        }

        return $this->getActiveScheduleFromCollection(
            $member->getStandaloneScheduleItems(),
            $member->station->getTimezoneObject(),
            $now,
            $excludeSpecialRules
        ) !== null;
    }

    /**
     * @param iterable<StationPlaylist> $playlists
     */
    private function isScheduleStartingBetween(
        iterable $playlists,
        DateTimeZone $stationTz,
        CarbonImmutable $from,
        CarbonImmutable $until
    ): bool {
        foreach ($playlists as $playlist) {
            if (!$playlist->is_enabled) {
                continue;
            }

            foreach ($playlist->schedule_items as $scheduleItem) {
                if (
                    !$this->shouldSchedulePlayNow($scheduleItem, $stationTz, $from, excludeSpecialRules: true)
                    && $this->shouldSchedulePlayNow($scheduleItem, $stationTz, $until, excludeSpecialRules: true)
                ) {
                    return true;
                }
            }
        }

        return false;
    }
}
