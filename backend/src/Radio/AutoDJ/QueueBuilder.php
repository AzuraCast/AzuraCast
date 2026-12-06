<?php

declare(strict_types=1);

namespace App\Radio\AutoDJ;

use App\Container\EntityManagerAwareTrait;
use App\Container\LoggerAwareTrait;
use App\Entity\Api\StationPlaylistQueue;
use App\Entity\Enums\PlaylistGroupAllowedRequests;
use App\Entity\Enums\PlaylistOrders;
use App\Entity\Enums\PlaylistRemoteTypes;
use App\Entity\Enums\PlaylistSources;
use App\Entity\Enums\PlaylistTypes;
use App\Entity\Repository\StationPlaylistMediaRepository;
use App\Entity\Repository\StationPlaylistRepository;
use App\Entity\Repository\StationQueueRepository;
use App\Entity\Repository\StationRequestRepository;
use App\Entity\Song;
use App\Entity\StationMedia;
use App\Entity\StationPlaylist;
use App\Entity\StationPlaylistGroup;
use App\Entity\StationPlaylistMedia;
use App\Entity\StationQueue;
use App\Event\Radio\BuildQueue;
use App\Radio\PlaylistParser;
use App\Utilities\UserUrlFilter;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Doctrine\Common\Collections\Collection;
use GuzzleHttp\Client;
use Psr\SimpleCache\CacheInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * The internal steps of the AutoDJ Queue building process.
 *
 * @phpstan-type PlaylistsBySchedulingType array<string, array<int|string, StationPlaylist>>
 */
final class QueueBuilder implements EventSubscriberInterface
{
    use LoggerAwareTrait;
    use EntityManagerAwareTrait;

    public function __construct(
        private readonly Scheduler $scheduler,
        private readonly DuplicatePrevention $duplicatePrevention,
        private readonly CacheInterface $cache,
        private readonly StationPlaylistRepository $spRepo,
        private readonly StationPlaylistMediaRepository $spmRepo,
        private readonly StationRequestRepository $requestRepo,
        private readonly StationQueueRepository $queueRepo,
        private readonly UserUrlFilter $userUrlFilter,
        private readonly Client $httpClient
    ) {
    }

    /**
     * @inheritDoc
     */
    public static function getSubscribedEvents(): array
    {
        return [
            BuildQueue::class => [
                ['getNextSongFromRequests', 5],
                ['calculateNextSong', 0],
            ],
        ];
    }

    /**
     * Determine the next-playing song for this station based on its playlist rotation rules.
     *
     * @param BuildQueue $event
     */
    public function calculateNextSong(BuildQueue $event): void
    {
        $this->logger->info('AzuraCast AutoDJ is calculating the next song to play...');

        $context = $event->getContext();

        $activePlaylistsByType = $this->assembleActivePlaylistsByType($context, $context->station->playlists);
        if (empty($activePlaylistsByType)) {
            $this->logger->warning('No valid playlists detected. Skipping AutoDJ calculations.');
            return;
        }

        $recentSongHistoryForDuplicatePrevention = $this->getRecentSongHistory($context);

        $this->logger->debug(
            'AutoDJ recent song playback history',
            [
                'history_duplicate_prevention' => $recentSongHistoryForDuplicatePrevention->playedTracks,
                'history_artist_duplicate_prevention' => $recentSongHistoryForDuplicatePrevention->artistPlayedTracks,
            ]
        );

        if (
            $this->iteratePlaylistTypesToPlayByPriority(
                $event,
                $activePlaylistsByType,
                $recentSongHistoryForDuplicatePrevention
            )
        ) {
            return;
        };

        if ($context->isInterrupting) {
            $this->logger->info('No interrupting tracks to play.');
        } else {
            $this->logger->error('No playable tracks were found.');
        }
    }

    /**
     * @param Collection<int, StationPlaylist> $playlists
     *
     * @return PlaylistsBySchedulingType
     */
    private function assembleActivePlaylistsByType(
        BuildQueueContext $context,
        Collection $playlists
    ): array {
        $activePlaylistsByType = [];

        foreach ($playlists as $playlist) {
            if ($playlist->playlist_groups->count() > 0) {
                // Members only join the general rotation while no ancestor group's schedule covers it
                if (
                    $playlist->schedule_items->count() === 0
                    || $this->scheduler->isPlaylistCoveredByGroupScheduleAt($playlist, $context->expectedPlayTime)
                ) {
                    continue;
                }
            }

            if ($playlist->isPlayable($context->isInterrupting)) {
                $type = $playlist->type->value;

                $subType = ($playlist->schedule_items->count() > 0) ? 'scheduled' : 'unscheduled';
                $activePlaylistsByType[$type . '_' . $subType][$playlist->id] = $playlist;
            }
        }

        return $activePlaylistsByType;
    }

    private function getRecentSongHistory(BuildQueueContext $context): RecentSongHistory
    {
        $station = $context->station;
        $expectedPlayTime = $context->expectedPlayTime;

        $timeRange = $station->backend_config->duplicate_prevention_time_range;
        $artistTimeRange = $station->backend_config->getDuplicatePreventionArtistTimeRange();

        $playedTracks = $this->queueRepo->getRecentlyPlayedByTimeRange($station, $expectedPlayTime, $timeRange);

        $artistPlayedTracks = ($artistTimeRange === $timeRange)
            ? $playedTracks
            : $this->queueRepo->getRecentlyPlayedByTimeRange($station, $expectedPlayTime, $artistTimeRange);

        return new RecentSongHistory($playedTracks, $artistPlayedTracks);
    }

    /**
     * @return string[]
     */
    private function assemblePlaylistTypesToPlayByPriority(): array
    {
        $typesToPlay = [
            PlaylistTypes::OncePerHour->value,
            PlaylistTypes::OncePerXSongs->value,
            PlaylistTypes::OncePerXMinutes->value,
            PlaylistTypes::Standard->value,
        ];

        $typesToPlayByPriority = [];
        foreach ($typesToPlay as $type) {
            $typesToPlayByPriority[] = $type . '_scheduled';
            $typesToPlayByPriority[] = $type . '_unscheduled';
        }

        return $typesToPlayByPriority;
    }

    /**
     * @param PlaylistsBySchedulingType $activePlaylistsByType
     *
     * @return array{
     *  eligiblePlaylists: array<int|string, int>,
     *  logPlaylists: array<array{
     *      id: int|string,
     *      name: string,
     *      weight: int
     *  }>
     * }
     */
    private function assembleEligiblePlaylistsAndPlaylistsLog(
        array $activePlaylistsByType,
        string $currentPlaylistType,
        DateTimeImmutable $expectedPlayTime
    ): array {
        $eligiblePlaylists = [];
        $logPlaylists = [];

        foreach ($activePlaylistsByType[$currentPlaylistType] as $playlistId => $playlist) {
            /** @var StationPlaylist $playlist */
            if (!$this->scheduler->shouldPlaylistPlayNow($playlist, $expectedPlayTime)) {
                continue;
            }

            $eligiblePlaylists[$playlistId] = $playlist->weight;

            $logPlaylists[] = [
                'id' => $playlist->id,
                'name' => $playlist->name,
                'weight' => $playlist->weight,
            ];
        }

        return [
            'eligiblePlaylists' => $eligiblePlaylists,
            'logPlaylists' => $logPlaylists,
        ];
    }

    /**
     * Apply a weighted shuffle to the given array in the form:
     *  [ key1 => weight1, key2 => weight2 ]
     *
     * Based on: https://gist.github.com/savvot/e684551953a1716208fbda6c4bb2f344
     *
     * @param array $original
     * @return array
     */
    private function weightedShuffle(array $original): array
    {
        $new = $original;
        $max = 1.0 / mt_getrandmax();

        array_walk(
            $new,
            static function (&$value) use ($max): void {
                $value = (mt_rand() * $max) ** (1.0 / $value);
            }
        );

        arsort($new);

        array_walk(
            $new,
            static function (&$value, $key) use ($original): void {
                $value = $original[$key];
            }
        );

        return $new;
    }

    /**
     * Given a specified playlist group, choose song(s) from the assigned playlists to play
     *
     * @param StationPlaylist $playlistGroup A playlist that is holding other playlists inside
     * @param bool $allowDuplicates Whether to return a media ID even if duplicates can't be prevented.
     * @param bool $ancestorAvoidsDuplicates Indicates if an ancestor group dictates its members to avoid duplicates
     * @param list<StationPlaylist> $playlistChain Group chain up to and including this group
     *
     * @return list<StationQueue> Selected queue entries, empty if no member returned a playable track
     */
    private function playSongFromPlaylistGroup(
        BuildQueueContext $context,
        StationPlaylist $playlistGroup,
        RecentSongHistory $recentSongHistory,
        bool $allowDuplicates = false,
        bool $ancestorAvoidsDuplicates = false,
        array $playlistChain = []
    ): array {
        $memberAvoidsDuplicates = $ancestorAvoidsDuplicates || $playlistGroup->avoid_duplicates;

        $entries = $this->playQueueOfPlaylistGroup(
            $context,
            $playlistGroup,
            $recentSongHistory,
            $allowDuplicates,
            $memberAvoidsDuplicates,
            $playlistChain
        );

        if (!empty($entries)) {
            return $entries;
        }

        $isScheduledToLoopOnce = $this->scheduler->isPlaylistScheduledToLoopOnceAt(
            $playlistGroup,
            $context->expectedPlayTime
        );

        // Start a new cycle so a cycle ending in schedule skip does not hand this slot to general rotation
        if ($entries === null && !$isScheduledToLoopOnce) {
            $this->spRepo->resetPlaylistGroupQueue($playlistGroup);

            $entries = $this->playQueueOfPlaylistGroup(
                $context,
                $playlistGroup,
                $recentSongHistory,
                $allowDuplicates,
                $memberAvoidsDuplicates,
                $playlistChain
            );

            if (!empty($entries)) {
                return $entries;
            }
        }

        $this->logger->warning(
            sprintf('Playlist Group "%s" did not return a playable track.', $playlistGroup->name),
            [
                'playlist_group_id' => $playlistGroup->id,
                'playlist_order' => $playlistGroup->order->value,
                'allow_duplicates' => $allowDuplicates,
            ]
        );

        return [];
    }

    /**
     * Play from the group's remaining member queue.
     *
     * Merged groups play every remaining member as one block, other groups only the next member
     * that returns a track.
     *
     * @param list<StationPlaylist> $playlistChain Group chain up to and including this group
     *
     * @return ?list<StationQueue> Null if skipped by its own schedule, empty if no track was found
     */
    private function playQueueOfPlaylistGroup(
        BuildQueueContext $context,
        StationPlaylist $playlistGroup,
        RecentSongHistory $recentSongHistory,
        bool $allowDuplicates,
        bool $memberAvoidsDuplicates,
        array $playlistChain
    ): ?array {
        return $playlistGroup->backendMerge()
            ? $this->playBlockFromPlaylistGroup(
                $context,
                $playlistGroup,
                $recentSongHistory,
                $allowDuplicates,
                $memberAvoidsDuplicates,
                $playlistChain
            )
            : $this->playPassOfPlaylistGroup(
                $context,
                $playlistGroup,
                $recentSongHistory,
                $allowDuplicates,
                $memberAvoidsDuplicates,
                $playlistChain
            );
    }

    /**
     * Run one pass over the group's remaining member queue and return the first member's track(s)
     *
     * @param list<StationPlaylist> $playlistChain Group chain up to and including this group
     *
     * @return ?list<StationQueue> Null if skipped by its own schedule, empty if no track was found
     */
    private function playPassOfPlaylistGroup(
        BuildQueueContext $context,
        StationPlaylist $playlistGroup,
        RecentSongHistory $recentSongHistory,
        bool $allowDuplicates,
        bool $memberAvoidsDuplicates,
        array $playlistChain
    ): ?array {
        $groupQueue = $this->getPlaylistGroupQueueForOrder($playlistGroup);
        $isNewCycle = $this->spRepo->isPlaylistGroupQueueCompletelyFilled($playlistGroup);
        $wasMemberSkippedBySchedule = false;

        foreach ($groupQueue as $selectedStationPlaylistGroup) {
            $memberEntries = $this->playGroupMember(
                $context,
                $playlistGroup,
                $selectedStationPlaylistGroup,
                $recentSongHistory,
                $allowDuplicates,
                $memberAvoidsDuplicates,
                $playlistChain
            );

            if (null === $memberEntries) {
                $wasMemberSkippedBySchedule = true;
                continue;
            }

            if ($memberEntries !== []) {
                return $memberEntries;
            }
        }

        return ($wasMemberSkippedBySchedule && !$isNewCycle) ? null : [];
    }

    /**
     * Try to play the given group member and update its rotation state.
     *
     * @param list<StationPlaylist> $playlistChain Group chain up to and including this group
     * @param ?DateTimeImmutable $memberPlayTime The member's start if it is later than the group's
     *
     * @return ?list<StationQueue> Null if skipped by its own schedule, empty if no track was found
     */
    private function playGroupMember(
        BuildQueueContext $context,
        StationPlaylist $playlistGroup,
        StationPlaylistGroup $selectedStationPlaylistGroup,
        RecentSongHistory $recentSongHistory,
        bool $allowDuplicates,
        bool $memberAvoidsDuplicates,
        array $playlistChain,
        ?DateTimeImmutable $memberPlayTime = null
    ): ?array {
        $groupPlayTime = $context->expectedPlayTime;

        $memberContext = ($memberPlayTime === null)
            ? $context
            : $context->withExpectedPlayTime($memberPlayTime);

        $selectedPlaylist = $selectedStationPlaylistGroup->playlist;

        if (!$this->scheduler->shouldPlaylistPlayNow($selectedPlaylist, $memberContext->expectedPlayTime)) {
            $selectedStationPlaylistGroup->played(
                $groupPlayTime->getTimestamp(),
                forceAdvance: true
            );

            $this->em->persist($selectedStationPlaylistGroup);

            return null;
        }

        $isFullCycleMember = $selectedStationPlaylistGroup->play_full_cycle;

        $isRequestsMember = $selectedPlaylist->source === PlaylistSources::Requests;

        $queuedBeforePlay = 0;
        if ($isFullCycleMember) {
            $queuedBeforePlay = $isRequestsMember
                ? count($this->requestRepo->getPlayableRequests(
                    $selectedPlaylist->station,
                    $memberContext->expectedPlayTime,
                    $recentSongHistory
                ))
                : count($this->spmRepo->getQueue($selectedPlaylist));
        }

        $selectedTracks = $this->selectTracksFromPlaylist(
            $memberContext,
            $selectedPlaylist,
            $recentSongHistory,
            $allowDuplicates,
            $memberAvoidsDuplicates,
            $playlistChain
        );

        // Keep the member's turn in the group even if it can't avoid duplicates
        if (
            $selectedTracks === null
            && $this->canRetrySongsMemberWithDuplicates($selectedPlaylist, $allowDuplicates, $memberAvoidsDuplicates)
        ) {
            $this->logger->info(
                sprintf(
                    'Member playlist "%s" cannot avoid duplicates; allowing them so it keeps its turn in the group.',
                    $selectedPlaylist->name
                ),
                [
                    'playlist_id' => $selectedPlaylist->id,
                    'playlist_group_id' => $playlistGroup->id,
                ]
            );

            $selectedTracks = $this->selectTracksFromPlaylist(
                $memberContext,
                $selectedPlaylist,
                $recentSongHistory,
                allowDuplicates: true,
                ancestorAvoidsDuplicates: $memberAvoidsDuplicates,
                ancestorChain: $playlistChain
            );
        }

        if ($selectedTracks instanceof StationQueue) {
            // Apply safety last-played check that setNextSongs uses
            $selectedTracks = ($context->lastPlayedSongId === $selectedTracks->song_id)
                ? null
                : [$selectedTracks];
        }

        if (!empty($selectedTracks)) {
            $playlistGroup->played_at = $groupPlayTime;
            $this->em->persist($playlistGroup);

            $keepQueued = false;
            if ($isFullCycleMember) {
                if (!$isRequestsMember && $queuedBeforePlay === 0) {
                    $queuedBeforePlay = $selectedPlaylist->media_items->count();
                }

                $keepQueued = $queuedBeforePlay > 1;
            }

            $selectedStationPlaylistGroup->played(
                $groupPlayTime->getTimestamp(),
                keepQueued: $keepQueued
            );
            $this->em->persist($selectedStationPlaylistGroup);

            return $selectedTracks;
        }

        $this->logger->warning(
            sprintf('Playlist "%s" did not return a playable track.', $selectedPlaylist->name),
            [
                'playlist_id' => $selectedPlaylist->id,
                'playlist_order' => $selectedPlaylist->order->value,
                'allow_duplicates' => $allowDuplicates,
            ]
        );

        $selectedStationPlaylistGroup->played(
            $groupPlayTime->getTimestamp(),
            forceAdvance: true
        );

        $this->em->persist($selectedStationPlaylistGroup);

        return [];
    }

    /**
     * Whether a member avoided duplicates to determine if allowing them could still return a track.
     */
    private function canRetrySongsMemberWithDuplicates(
        StationPlaylist $member,
        bool $allowDuplicates,
        bool $memberAvoidsDuplicates
    ): bool {
        return !$allowDuplicates
            && $member->source === PlaylistSources::Songs
            && !$member->backendMerge()
            && ($memberAvoidsDuplicates || $member->avoid_duplicates);
    }

    /**
     * Plays one full rotation pass of a "merge" playlist group as a single block.
     *
     * Sequential & shuffle pick with regular per-slot logic until internal queue is empty.
     * Internal queue intentionally not refilled mid-block, since it would restart pass.
     * Random groups have no rotation state, single random pass with one pick per member used instead.
     *
     * @param list<StationPlaylist> $playlistChain Group chain up to and including this group
     *
     * @return ?list<StationQueue> Null if skipped by its own schedule, empty if no track was found
     */
    private function playBlockFromPlaylistGroup(
        BuildQueueContext $context,
        StationPlaylist $playlistGroup,
        RecentSongHistory $recentSongHistory,
        bool $allowDuplicates,
        bool $memberAvoidsDuplicates,
        array $playlistChain
    ): ?array {
        $blockEntries = [];
        $blockHistory = $recentSongHistory;

        $memberStart = CarbonImmutable::instance($context->expectedPlayTime);

        $remainingIterations = $this->getBlockIterationCap(
            $playlistGroup,
            $context->expectedPlayTime
        );

        $slotQueue = $this->getPlaylistGroupQueueForOrder($playlistGroup);
        $isNewCycle = $this->spRepo->isPlaylistGroupQueueCompletelyFilled($playlistGroup);
        $wasMemberSkippedBySchedule = false;

        while ($slotQueue !== []) {
            $selectedStationPlaylistGroup = $slotQueue[0];

            // The block's start already includes the start tolerance,
            // for later members it is applied to their own schedule
            $memberPlayTime = ($blockEntries === [])
                ? $memberStart
                : $this->scheduler->applyPlaylistScheduleStartTolerance(
                    $selectedStationPlaylistGroup->playlist,
                    $memberStart
                );

            $memberEntries = $this->playGroupMember(
                $context,
                $playlistGroup,
                $selectedStationPlaylistGroup,
                $blockHistory,
                $allowDuplicates,
                $memberAvoidsDuplicates,
                $playlistChain,
                $memberPlayTime
            );

            if ($memberEntries === null) {
                $wasMemberSkippedBySchedule = true;
            }

            if (!empty($memberEntries)) {
                $blockEntries = [
                    ...$blockEntries,
                    ...$memberEntries,
                ];

                foreach ($memberEntries as $memberEntry) {
                    $blockHistory = $blockHistory->withPlayedTrack([
                        'song_id' => $memberEntry->song_id,
                        'text' => $memberEntry->text,
                        'artist' => $memberEntry->artist,
                        'title' => $memberEntry->title,
                        'timestamp_played' => $context->expectedPlayTime->getTimestamp(),
                    ]);

                    $memberStart = ExpectedPlayTime::afterTrack(
                        $context->station,
                        $memberStart,
                        $memberEntry->duration
                    );
                }
            }

            if (--$remainingIterations <= 0) {
                $this->logger->warning(
                    sprintf(
                        'Merged Playlist Group "%s" block reached its iteration cap; stopping the pass early.',
                        $playlistGroup->name
                    ),
                    [
                        'playlist_group_id' => $playlistGroup->id,
                        'block_entries' => count($blockEntries),
                    ]
                );

                break;
            }

            $this->em->flush();

            ($playlistGroup->order === PlaylistOrders::Random)
                ? array_shift($slotQueue)
                : $slotQueue = $this->spRepo->getPlaylistGroupQueue($playlistGroup);
        }

        return ($blockEntries === [] && $wasMemberSkippedBySchedule && !$isNewCycle)
            ? null
            : $blockEntries;
    }

    /**
     * Get max iterations a merged group block may use.
     *
     * Per slot expected pick count plus one potential skip,
     * each iteration "consumes" one pick even if nothing actually picked.
     *
     * Prevents the block loop ending up with rotation state that never advances.
     */
    private function getBlockIterationCap(
        StationPlaylist $playlistGroup,
        DateTimeImmutable $expectedPlayTime
    ): int {
        $iterationCap = 0;
        $playableRequestCount = null;

        foreach ($playlistGroup->playlists as $member) {
            $iterationCap++;

            if (!$member->play_full_cycle) {
                $iterationCap += max(1, $member->consecutive_plays);
                continue;
            }

            if ($member->playlist->source === PlaylistSources::Requests) {
                $playableRequestCount ??= count($this->requestRepo->getPlayableRequests(
                    $playlistGroup->station,
                    $expectedPlayTime
                ));

                $iterationCap += max(1, $playableRequestCount);
                continue;
            }

            $iterationCap += max(1, $member->playlist->media_items->count());
        }

        return $iterationCap;
    }

    /**
     * @param PlaylistsBySchedulingType $activePlaylistsByType
     *
     * @return bool Returns true if playable track(s) found and registered
     */
    private function iteratePlaylistTypesToPlayByPriority(
        BuildQueue $event,
        array $activePlaylistsByType,
        RecentSongHistory $recentSongHistoryForDuplicatePrevention
    ): bool {
        $playlistTypesToPlayByPriority = $this->assemblePlaylistTypesToPlayByPriority();

        foreach ($playlistTypesToPlayByPriority as $currentPlaylistType) {
            if (empty($activePlaylistsByType[$currentPlaylistType])) {
                continue;
            }

            [
                'eligiblePlaylists' => $eligiblePlaylists,
                'logPlaylists' => $logPlaylists,
            ] = $this->assembleEligiblePlaylistsAndPlaylistsLog(
                $activePlaylistsByType,
                $currentPlaylistType,
                $event->getExpectedPlayTime()
            );

            if (empty($eligiblePlaylists)) {
                continue;
            }

            $this->logger->info(
                sprintf(
                    '%d playable playlist(s) of type "%s" found.',
                    count($eligiblePlaylists),
                    $currentPlaylistType
                ),
                ['playlists' => $logPlaylists]
            );

            $eligiblePlaylists = $this->weightedShuffle($eligiblePlaylists);

            // Loop through the playlists and attempt to play them with no duplicates first,
            // then loop through them again while allowing duplicates.
            foreach ([false, true] as $allowDuplicates) {
                foreach ($eligiblePlaylists as $playlistId => $weight) {
                    $playlist = $activePlaylistsByType[$currentPlaylistType][$playlistId];

                    $hasRegisteredTrack = $this->playSongFromPlaylist(
                        $event,
                        $playlist,
                        $recentSongHistoryForDuplicatePrevention,
                        $allowDuplicates
                    );

                    if ($hasRegisteredTrack) {
                        $this->logger->info(
                            'Playable track(s) found and registered.',
                            [
                                'next_song' => (string) $event,
                            ]
                        );

                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @return StationPlaylistGroup[]
     */
    private function getPlaylistGroupQueueForOrder(StationPlaylist $playlistGroup): array
    {
        if (PlaylistOrders::Random === $playlistGroup->order) {
            return $this->spRepo->getPlaylistGroupQueue($playlistGroup);
        }

        $playlistGroupQueue = $this->spRepo->getPlaylistGroupQueue($playlistGroup);
        if (empty($playlistGroupQueue)) {
            $this->spRepo->resetPlaylistGroupQueue($playlistGroup);

            $playlistGroupQueue = $this->spRepo->getPlaylistGroupQueue($playlistGroup);
        }

        return $playlistGroupQueue;
    }

    /**
     * Given a specified playlist, choose a song from the playlist to play and register it
     *
     * @param bool $allowDuplicates Whether to return a media ID even if duplicates can't be prevented.
     * @param bool $ancestorAvoidsDuplicates Indicates if an ancestor group dictates its members to avoid duplicates
     * @param list<StationPlaylist> $ancestorChain Group chain this playlist was reached through
     *
     * @return bool Returns true if a track has been selected and registered
     */
    private function playSongFromPlaylist(
        BuildQueue $event,
        StationPlaylist $playlist,
        RecentSongHistory $recentSongHistory,
        bool $allowDuplicates = false,
        bool $ancestorAvoidsDuplicates = false,
        array $ancestorChain = []
    ): bool {
        $selectedTracksResult = $this->selectTracksFromPlaylist(
            $event->getContext(),
            $playlist,
            $recentSongHistory,
            $allowDuplicates,
            $ancestorAvoidsDuplicates,
            $ancestorChain
        );

        if (PlaylistSources::Requests === $playlist->source && null !== $selectedTracksResult) {
            $event->setNextSongs($selectedTracksResult);
            return true;
        }

        if ($event->setNextSongs($selectedTracksResult)) {
            return true;
        }

        $this->logger->warning(
            sprintf('Playlist "%s" did not return a playable track.', $playlist->name),
            [
                'playlist_id' => $playlist->id,
                'playlist_order' => $playlist->order->value,
                'allow_duplicates' => $allowDuplicates,
            ]
        );

        return false;
    }

    /**
     * Determine the track(s) the given playlist wants to register
     *
     * @param bool $allowDuplicates Whether to return a media ID even if duplicates can't be prevented.
     * @param bool $ancestorAvoidsDuplicates Indicates if an ancestor group dictates its members to avoid duplicates
     * @param list<StationPlaylist> $ancestorChain Group chain this playlist was reached through
     *
     * @return StationQueue|list<StationQueue>|null
     */
    private function selectTracksFromPlaylist(
        BuildQueueContext $context,
        StationPlaylist $playlist,
        RecentSongHistory $recentSongHistory,
        bool $allowDuplicates = false,
        bool $ancestorAvoidsDuplicates = false,
        array $ancestorChain = []
    ): StationQueue|array|null {
        $playlistChain = [...$ancestorChain, $playlist];
        $playlistChainSnapshot = $this->snapshotPlaylistChain($playlistChain);

        $selectedTracksResult = match ($playlist->source) {
            PlaylistSources::RemoteUrl => $this->getSongFromRemotePlaylist(
                $playlist,
                $context->expectedPlayTime,
                $playlistChainSnapshot
            ),

            PlaylistSources::Playlists => $this->playSongFromPlaylistGroup(
                $context,
                $playlist,
                $recentSongHistory,
                $allowDuplicates,
                $ancestorAvoidsDuplicates,
                $playlistChain
            ),

            PlaylistSources::Songs => $this->playSongFromSongsPlaylist(
                $context,
                $playlist,
                $recentSongHistory,
                $allowDuplicates,
                $ancestorAvoidsDuplicates,
                $playlistChainSnapshot
            ),

            PlaylistSources::Requests => $this->playSongFromRequestsPlaylist(
                $context,
                $playlist,
                $recentSongHistory,
                $playlistChainSnapshot
            ),
        };

        // Tracks from a group already have the window start from the full chain
        if ($playlist->source !== PlaylistSources::Playlists) {
            $selectedTracks = ($selectedTracksResult instanceof StationQueue)
                ? [$selectedTracksResult]
                : ($selectedTracksResult ?? []);

            if ($selectedTracks !== []) {
                $scheduleWindowStart = $this->scheduler->getLatestActiveScheduleWindowStart(
                    $playlistChain,
                    $context->expectedPlayTime
                );

                foreach ($selectedTracks as $selectedTrack) {
                    $selectedTrack->timestamp_schedule_start = $scheduleWindowStart;
                }
            }
        }

        return $selectedTracksResult ?: null;
    }

    /**
     * Snapshot names of playlist group chain for persisting alongside queue entry
     *
     * @param list<StationPlaylist> $playlistChain
     *
     * @return ?list<string>
     */
    private function snapshotPlaylistChain(array $playlistChain): ?array
    {
        if (count($playlistChain) < 2) {
            return null;
        }

        return array_map(
            static fn(StationPlaylist $playlist): string => $playlist->name,
            $playlistChain
        );
    }

    /**
     * @param bool $allowDuplicates Whether to return a media ID even if duplicates can't be prevented.
     * @param bool $ancestorAvoidsDuplicates Indicates if an ancestor group dictates its members to avoid duplicates
     * @param ?list<string> $playlistChainSnapshot Name snapshot of the group chain this playlist was reached through
     *
     * @return StationQueue|list<StationQueue>|null
     */
    private function playSongFromSongsPlaylist(
        BuildQueueContext $context,
        StationPlaylist $playlist,
        RecentSongHistory $recentSongHistory,
        bool $allowDuplicates = false,
        bool $ancestorAvoidsDuplicates = false,
        ?array $playlistChainSnapshot = null
    ): StationQueue|array|null {
        if ($playlist->backendMerge()) {
            $this->spmRepo->resetQueue($playlist);

            $queueEntries = array_values(
                array_filter(
                    array_map(
                        function (StationPlaylistQueue $validTrack) use ($playlist, $context, $playlistChainSnapshot) {
                            return $this->makeQueueFromApi(
                                $validTrack,
                                $playlist,
                                $context->expectedPlayTime,
                                $playlistChainSnapshot
                            );
                        },
                        $this->spmRepo->getQueue($playlist)
                    )
                )
            );

            if (!empty($queueEntries)) {
                $playlist->played_at = $context->expectedPlayTime;
                $this->em->persist($playlist);
                return $queueEntries;
            }
        } else {
            $validTrack = match ($playlist->order) {
                PlaylistOrders::Random => $this->getRandomMediaIdFromPlaylist(
                    $playlist,
                    $recentSongHistory,
                    $allowDuplicates,
                    $ancestorAvoidsDuplicates
                ),
                PlaylistOrders::Sequential => $this->getSequentialMediaIdFromPlaylist(
                    $playlist,
                    $recentSongHistory,
                    $allowDuplicates,
                    $ancestorAvoidsDuplicates
                ),
                PlaylistOrders::Shuffle => $this->getShuffledMediaIdFromPlaylist(
                    $playlist,
                    $recentSongHistory,
                    $allowDuplicates,
                    $ancestorAvoidsDuplicates
                )
            };

            if (null !== $validTrack) {
                $queueEntry = $this->makeQueueFromApi(
                    $validTrack,
                    $playlist,
                    $context->expectedPlayTime,
                    $playlistChainSnapshot
                );

                if (null !== $queueEntry) {
                    $playlist->played_at = $context->expectedPlayTime;
                    $this->em->persist($playlist);
                    return $queueEntry;
                }
            }
        }

        return null;
    }

    /**
     * @param ?list<string> $playlistChainSnapshot Name snapshot of the group chain this playlist was reached through
     */
    private function playSongFromRequestsPlaylist(
        BuildQueueContext $context,
        StationPlaylist $playlist,
        RecentSongHistory $recentSongHistory,
        ?array $playlistChainSnapshot = null
    ): ?StationQueue {
        if ($this->areRequestsBlockedByAncestors($playlist, $context->expectedPlayTime)) {
            return null;
        }

        $request = $this->requestRepo->getNextPlayableRequest(
            $playlist->station,
            $context->expectedPlayTime,
            $recentSongHistory
        );

        if (null === $request) {
            return null;
        }

        $this->logger->debug(sprintf(
            'Queueing next song from request ID %d via Requests playlist "%s".',
            $request->id,
            $playlist->name
        ));

        $stationQueueEntry = StationQueue::fromRequest($request);
        $stationQueueEntry->playlist = $playlist;
        $stationQueueEntry->playlist_chain = $playlistChainSnapshot;
        $this->em->persist($stationQueueEntry);

        $request->played_at = $context->expectedPlayTime;
        $this->em->persist($request);

        $playlist->played_at = $context->expectedPlayTime;
        $this->em->persist($playlist);

        return $stationQueueEntry;
    }

    /**
     * @param ?list<string> $playlistChainSnapshot Name snapshot of the group chain this playlist was reached through
     */
    private function makeQueueFromApi(
        StationPlaylistQueue $validTrack,
        StationPlaylist $playlist,
        DateTimeImmutable $expectedPlayTime,
        ?array $playlistChainSnapshot = null,
    ): ?StationQueue {
        $mediaToPlay = $this->em->find(StationMedia::class, $validTrack->media_id);
        if (!$mediaToPlay instanceof StationMedia) {
            return null;
        }

        $spm = $this->em->find(StationPlaylistMedia::class, $validTrack->spm_id);
        if ($spm instanceof StationPlaylistMedia) {
            $spm->played($expectedPlayTime->getTimestamp());
            $this->em->persist($spm);
        }

        $stationQueueEntry = StationQueue::fromMedia($playlist->station, $mediaToPlay);
        $stationQueueEntry->playlist = $playlist;
        $stationQueueEntry->playlist_chain = $playlistChainSnapshot;

        $this->em->persist($stationQueueEntry);

        return $stationQueueEntry;
    }

    /**
     * @param ?list<string> $playlistChainSnapshot Name snapshot of the group chain this playlist was reached through
     */
    private function getSongFromRemotePlaylist(
        StationPlaylist $playlist,
        DateTimeImmutable $expectedPlayTime,
        ?array $playlistChainSnapshot = null
    ): ?StationQueue {
        $mediaToPlay = $this->getMediaFromRemoteUrl($playlist);

        if (is_array($mediaToPlay)) {
            [$mediaUri, $mediaDuration] = $mediaToPlay;

            $playlist->played_at = $expectedPlayTime;
            $this->em->persist($playlist);

            $stationQueueEntry = new StationQueue(
                $playlist->station,
                Song::createFromText('Remote Playlist URL')
            );

            $stationQueueEntry->playlist = $playlist;
            $stationQueueEntry->playlist_chain = $playlistChainSnapshot;
            $stationQueueEntry->autodj_custom_uri = $mediaUri;
            $stationQueueEntry->duration = $mediaDuration;

            $this->em->persist($stationQueueEntry);

            return $stationQueueEntry;
        }

        return null;
    }

    /**
     * Returns either an array containing the URL of a remote stream and the duration,
     * an array with a media id and the duration or null if no media has been found.
     *
     * @return array{string|null, int}|null
     */
    private function getMediaFromRemoteUrl(StationPlaylist $playlist): ?array
    {
        $remoteType = $playlist->remote_type ?? PlaylistRemoteTypes::Stream;

        // Handle a raw stream URL of possibly indeterminate length.
        if (PlaylistRemoteTypes::Stream === $remoteType) {
            // Annotate a hard-coded "duration" parameter to avoid infinite play for scheduled playlists.
            $duration = $this->scheduler->getPlaylistScheduleDuration($playlist);
            return [$playlist->remote_url, $duration];
        }

        // Handle a remote playlist containing songs or streams.
        $queueCacheKey = 'playlist_queue.' . $playlist->id;

        $mediaQueue = $this->cache->get($queueCacheKey);
        if (empty($mediaQueue)) {
            $mediaQueue = [];

            $playlistRemoteUrl = $this->userUrlFilter->filterSensitiveUserUrl(
                $playlist->remote_url,
                'Playlist Remote URL'
            );

            $httpResponse = $this->httpClient->get($playlistRemoteUrl);

            $playlistRaw = $httpResponse->getBody()->getContents();
            if (!empty($playlistRaw)) {
                $mediaQueue = PlaylistParser::getSongs($playlistRaw);
            }
        }

        $mediaId = null;
        if (!empty($mediaQueue)) {
            $mediaId = array_shift($mediaQueue);
        }

        // Save the modified cache, sans the now-missing entry.
        $this->cache->set($queueCacheKey, $mediaQueue, 6000);

        return ($mediaId)
            ? [$mediaId, 0]
            : null;
    }

    /**
     * @param bool $allowDuplicates Whether to return a media ID even if duplicates can't be prevented.
     * @param bool $ancestorAvoidsDuplicates Indicates if an ancestor group dictates its members to avoid duplicates
     */
    private function getRandomMediaIdFromPlaylist(
        StationPlaylist $playlist,
        RecentSongHistory $recentSongHistory,
        bool $allowDuplicates,
        bool $ancestorAvoidsDuplicates = false
    ): ?StationPlaylistQueue {
        $mediaQueue = $this->spmRepo->getQueue($playlist);

        if ($ancestorAvoidsDuplicates || $playlist->avoid_duplicates) {
            return $this->duplicatePrevention->preventDuplicates($mediaQueue, $recentSongHistory, $allowDuplicates);
        }

        return array_shift($mediaQueue);
    }

    /**
     * @param bool $allowDuplicates Whether to return a media ID even if duplicates can't be prevented.
     * @param bool $ancestorAvoidsDuplicates Indicates if an ancestor group dictates its members to avoid duplicates
     */
    private function getSequentialMediaIdFromPlaylist(
        StationPlaylist $playlist,
        RecentSongHistory $recentSongHistory,
        bool $allowDuplicates = false,
        bool $ancestorAvoidsDuplicates = false
    ): ?StationPlaylistQueue {
        $mediaQueue = $this->spmRepo->getQueue($playlist);
        if (empty($mediaQueue)) {
            $this->spmRepo->resetQueue($playlist);
            $mediaQueue = $this->spmRepo->getQueue($playlist);
        }

        // Apply duplicate prevention if enabled for this playlist or one of its ancestor group
        if ($ancestorAvoidsDuplicates || $playlist->avoid_duplicates) {
            $queueItem = $this->duplicatePrevention->preventDuplicates(
                $mediaQueue,
                $recentSongHistory,
                $allowDuplicates
            );
            if (null !== $queueItem) {
                return $queueItem;
            }
        }

        // Fallback: return first item in queue if duplicate prevention is disabled or no match found
        return array_shift($mediaQueue);
    }

    /**
     * @param bool $allowDuplicates Whether to return a media ID even if duplicates can't be prevented.
     * @param bool $ancestorAvoidsDuplicates Indicates if an ancestor group dictates its members to avoid duplicates
     */
    private function getShuffledMediaIdFromPlaylist(
        StationPlaylist $playlist,
        RecentSongHistory $recentSongHistory,
        bool $allowDuplicates,
        bool $ancestorAvoidsDuplicates = false
    ): ?StationPlaylistQueue {
        $mediaQueue = $this->spmRepo->getQueue($playlist);
        if (empty($mediaQueue)) {
            $this->spmRepo->resetQueue($playlist);
            $mediaQueue = $this->spmRepo->getQueue($playlist);
        }

        if (!$ancestorAvoidsDuplicates && !$playlist->avoid_duplicates) {
            return array_shift($mediaQueue);
        }

        $queueItem = $this->duplicatePrevention->preventDuplicates($mediaQueue, $recentSongHistory, $allowDuplicates);
        if (null !== $queueItem || $allowDuplicates) {
            return $queueItem;
        }

        // Reshuffle the queue.
        $this->logger->warning(
            'Duplicate prevention yielded no playable song; resetting song queue.'
        );

        $this->spmRepo->resetQueue($playlist);
        $mediaQueue = $this->spmRepo->getQueue($playlist);

        return $this->duplicatePrevention->preventDuplicates($mediaQueue, $recentSongHistory);
    }

    /**
     * Walk down from a group through nested members to check allowed_requests.
     *
     * For non-random playlists we only need to check the next in the queue but
     * for random order we have basically check if any in the hierarchy blocks the requests
     * and treat it authoritatively since we cannot determine which would be next exactly.
     *
     * Returns true if any level blocks the request.
     */
    private function isRequestBlockedInHierarchy(
        StationPlaylist $group,
        ?StationMedia $requestedMedia,
        DateTimeImmutable $expectedPlayTime
    ): bool {
        foreach ($this->getPossibleNextGroupMembers($group, $expectedPlayTime) as $member) {
            if ($member->allowed_requests === PlaylistGroupAllowedRequests::None) {
                $this->logger->debug(sprintf(
                    'Playlist group member "%s" blocks requests (allowed_requests=none).',
                    $member->playlist->name
                ));
                return true;
            }

            if (
                $member->allowed_requests === PlaylistGroupAllowedRequests::Playlist
                && $requestedMedia !== null
                && !$this->spmRepo->isMediaInPlaylist($requestedMedia, $member->playlist)
            ) {
                $this->logger->debug(sprintf(
                    'Request blocked, media not in subtree of member "%s".',
                    $member->playlist->name
                ));
                return true;
            }

            if ($member->playlist->source === PlaylistSources::Playlists) {
                if ($this->isRequestBlockedInHierarchy($member->playlist, $requestedMedia, $expectedPlayTime)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Advance the slots that permitted a global request.
     *
     * Random groups have no rotation state and play full cycle slots last until their cycle completes.
     */
    private function consumeRequestSlotInHierarchy(
        StationPlaylist $group,
        DateTimeImmutable $expectedPlayTime
    ): void {
        if ($group->order === PlaylistOrders::Random) {
            return;
        }

        $slot = $this->getNextPlayableGroupMember($group, $expectedPlayTime)
            ?? $this->getNextPlayableGroupMemberOfNewCycle($group, $expectedPlayTime);

        if ($slot === null) {
            return;
        }

        $this->skipGroupMembersBefore($group, $slot, $expectedPlayTime);

        if ($slot->playlist->source === PlaylistSources::Playlists) {
            $this->consumeRequestSlotInHierarchy($slot->playlist, $expectedPlayTime);
        }

        $slot->played(
            $expectedPlayTime->getTimestamp(),
            keepQueued: $slot->play_full_cycle
        );
        $this->em->persist($slot);

        $group->played_at = $expectedPlayTime;
        $this->em->persist($group);
    }

    /**
     * Mark the members queued before a slot as played, the way a group pass skips members that can't play now.
     *
     * Otherwise they stay queued and can still play later in the same cycle.
     */
    private function skipGroupMembersBefore(
        StationPlaylist $group,
        StationPlaylistGroup $slot,
        DateTimeImmutable $expectedPlayTime
    ): void {
        foreach ($this->spRepo->getPlaylistGroupQueue($group) as $member) {
            if ($member === $slot) {
                return;
            }

            $member->played($expectedPlayTime->getTimestamp(), forceAdvance: true);
            $this->em->persist($member);
        }
    }

    /**
     * Get the queued member a group pass plays next, skipping members that can't play now.
     *
     * Resets a fully played queue first so the next cycle's first member is returned.
     */
    private function getNextPlayableGroupMember(
        StationPlaylist $group,
        DateTimeImmutable $expectedPlayTime
    ): ?StationPlaylistGroup {
        return array_find(
            $this->getPlaylistGroupQueueForOrder($group),
            fn(StationPlaylistGroup $member): bool => $this->scheduler->shouldPlaylistPlayNow(
                $member->playlist,
                $expectedPlayTime
            )
        );
    }

    /**
     * Start a new cycle once every queued member is skipped and get its first member that can play now.
     *
     * Groups that loop once or are already on a new cycle don't start another one.
     */
    private function getNextPlayableGroupMemberOfNewCycle(
        StationPlaylist $group,
        DateTimeImmutable $expectedPlayTime
    ): ?StationPlaylistGroup {
        if (
            $this->scheduler->isPlaylistScheduledToLoopOnceAt($group, $expectedPlayTime)
            || $this->spRepo->isPlaylistGroupQueueCompletelyFilled($group)
        ) {
            return null;
        }

        $this->spRepo->resetPlaylistGroupQueue($group);

        return $this->getNextPlayableGroupMember($group, $expectedPlayTime);
    }

    /**
     * Get the members a group could play next.
     *
     * Members that can't play now are skipped. Once every queued member is skipped, the next one
     * comes from a new cycle, unless the group loops once. That cycle isn't started here, so the
     * queue is only reset when it's already empty. Random groups and new shuffled cycles may
     * start with any member, so all of them are returned.
     *
     * @return StationPlaylistGroup[]
     */
    private function getPossibleNextGroupMembers(
        StationPlaylist $group,
        DateTimeImmutable $expectedPlayTime
    ): array {
        if ($group->order === PlaylistOrders::Random) {
            return $this->getPlayableGroupMembers($group, $expectedPlayTime);
        }

        $nextMember = $this->getNextPlayableGroupMember($group, $expectedPlayTime);
        if ($nextMember !== null) {
            return [$nextMember];
        }

        if ($this->scheduler->isPlaylistScheduledToLoopOnceAt($group, $expectedPlayTime)) {
            return [];
        }

        $playableMembers = $this->getPlayableGroupMembers($group, $expectedPlayTime);

        return ($group->order === PlaylistOrders::Sequential)
            ? array_slice($playableMembers, 0, 1)
            : $playableMembers;
    }

    /**
     * Get the enabled members of a group that can play now.
     *
     * @return StationPlaylistGroup[]
     */
    private function getPlayableGroupMembers(
        StationPlaylist $group,
        DateTimeImmutable $expectedPlayTime
    ): array {
        return $group->playlists->filter(
            fn(StationPlaylistGroup $member): bool => $member->playlist->is_enabled
                && $this->scheduler->shouldPlaylistPlayNow($member->playlist, $expectedPlayTime)
        )->getValues();
    }

    /**
     * Walk up from a playlist through its group memberships, to check allowed_requests.
     *
     * A none slot only blocks while its group is enabled and can play now:
     * - on its own, with a schedule that no parent covers
     * - through enabled groups up to a scheduled root that is active
     *
     * Unscheduled roots don't count, so an unscheduled playlist can't block the whole station.
     */
    private function areRequestsBlockedByAncestors(
        StationPlaylist $playlist,
        DateTimeImmutable $expectedPlayTime
    ): bool {
        foreach ($playlist->playlist_groups as $membership) {
            if (
                $membership->allowed_requests === PlaylistGroupAllowedRequests::None
                && $this->canGroupPlayNow($membership->playlist_group, $expectedPlayTime)
            ) {
                $this->logger->debug(sprintf(
                    'Requests blocked for "%s", ancestor group membership has allowed_requests=none.',
                    $playlist->name
                ));
                return true;
            }

            if ($this->areRequestsBlockedByAncestors($membership->playlist_group, $expectedPlayTime)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Walk up from a group and return whether it can play now, on its own or through a chain of
     * enabled parents up to a scheduled root.
     *
     * @param int[] $visitedIds
     */
    private function canGroupPlayNow(
        StationPlaylist $group,
        DateTimeImmutable $expectedPlayTime,
        array $visitedIds = []
    ): bool {
        if (!$group->is_enabled || in_array($group->id, $visitedIds, true)) {
            return false;
        }

        // Parents skip a group that can't play now, so it doesn't play through them either
        if (!$this->scheduler->shouldPlaylistPlayNow($group, $expectedPlayTime)) {
            return false;
        }

        // Scheduled groups play on their own while no parent's schedule covers them, same as roots
        if (
            $group->schedule_items->count() > 0
            && !$this->scheduler->isPlaylistCoveredByGroupScheduleAt($group, $expectedPlayTime)
        ) {
            return true;
        }

        $visitedIds[] = $group->id;

        foreach ($group->playlist_groups as $parentMembership) {
            if ($this->canGroupPlayNow($parentMembership->playlist_group, $expectedPlayTime, $visitedIds)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Walk up from a playlist through its group memberships to check it can actually play now.
     *
     * It's reachable if one of these is true:
     * - is a top-level playlist
     * - is scheduled on its own
     * - is a member of a playable group inside its schedule window that is reachable itself
     *
     * A group between its interval plays (once per X songs / minutes / hour) still counts,
     * so requests wait for the group's next play instead of going through the global queue.
     *
     * @param int[] $visitedIds
     */
    private function isPlaylistReachableInHierarchy(
        StationPlaylist $playlist,
        DateTimeImmutable $expectedPlayTime,
        array $visitedIds = []
    ): bool {
        if ($playlist->playlist_groups->count() === 0) {
            return true;
        }

        // Scheduled members play on their own while no ancestor group's schedule covers them
        if (
            $playlist->schedule_items->count() > 0
            && !$this->scheduler->isPlaylistCoveredByGroupScheduleAt($playlist, $expectedPlayTime)
        ) {
            return true;
        }

        $visitedIds[] = $playlist->id;

        foreach ($playlist->playlist_groups as $membership) {
            $group = $membership->playlist_group;

            if (
                in_array($group->id, $visitedIds, true)
                || !$group->isPlayable()
                || !$this->scheduler->isPlaylistScheduledToPlayNow($group, $expectedPlayTime)
            ) {
                continue;
            }

            if ($this->isPlaylistReachableInHierarchy($group, $expectedPlayTime, $visitedIds)) {
                return true;
            }
        }

        return false;
    }

    public function getNextSongFromRequests(BuildQueue $event): void
    {
        $context = $event->getContext();

        // Don't use this to cue requests.
        if ($context->isInterrupting) {
            return;
        }

        $expectedPlayTime = $context->expectedPlayTime;
        $station = $context->station;

        if ($station->requests_only_via_playlists) {
            return;
        }

        foreach ($station->playlists as $playlist) {
            /** @var StationPlaylist $playlist */
            if (!$playlist->is_enabled) {
                continue;
            }

            foreach ($playlist->schedule_items as $scheduleItem) {
                if (
                    $scheduleItem->prevent_requests
                    && $this->scheduler->shouldSchedulePlayNow(
                        $scheduleItem,
                        $station->getTimezoneObject(),
                        $expectedPlayTime,
                        excludeSpecialRules: true
                    )
                ) {
                    $this->logger->debug(sprintf(
                        'Schedule item on playlist "%s" is blocking the global request queue.',
                        $playlist->name
                    ));
                    return;
                }
            }
        }

        foreach ($station->playlists as $playlist) {
            if (!$playlist->isPlayable($context->isInterrupting)) {
                continue;
            }

            if (!$this->scheduler->shouldPlaylistPlayNow($playlist, $expectedPlayTime)) {
                continue;
            }

            if (PlaylistSources::Requests === $playlist->source) {
                if (!$this->isPlaylistReachableInHierarchy($playlist, $expectedPlayTime)) {
                    $this->logger->debug(sprintf(
                        'Playlist "%s" cannot play through its playlist groups now; not controlling request queue.',
                        $playlist->name
                    ));
                    continue;
                }

                $this->logger->debug(sprintf(
                    'Playlist "%s" is controlling request queue and due now; skipping regular request queue.',
                    $playlist->name
                ));
                return;
            }
        }

        $request = $this->requestRepo->getNextPlayableRequest($station, $expectedPlayTime);
        if (null === $request) {
            return;
        }

        $requestPermittingGroups = [];
        foreach ($station->playlists as $playlist) {
            if (
                !$playlist->is_enabled
                || $playlist->source !== PlaylistSources::Playlists
                || $playlist->schedule_items->count() === 0
            ) {
                continue;
            }

            // Mirrors assembleActivePlaylistsByType(): a scheduled member that is currently
            // covered by an active ancestor chain cannot fire at the top level, so its
            // request rules do not apply here.
            if (
                $playlist->playlist_groups->count() > 0
                && $this->scheduler->isPlaylistCoveredByGroupScheduleAt($playlist, $expectedPlayTime)
            ) {
                continue;
            }

            if (!$this->scheduler->shouldPlaylistPlayNow($playlist, $expectedPlayTime)) {
                continue;
            }

            if ($this->isRequestBlockedInHierarchy($playlist, $request->track, $expectedPlayTime)) {
                return;
            }

            $requestPermittingGroups[] = $playlist;
        }

        // Consume only after every group permitted the request
        foreach ($requestPermittingGroups as $playlistGroup) {
            // Interval types stay due, so their slot plays right after the request
            if (PlaylistTypes::Standard === $playlistGroup->type) {
                $this->consumeRequestSlotInHierarchy($playlistGroup, $expectedPlayTime);
            }
        }

        $this->logger->debug(sprintf('Queueing next song from request ID %d.', $request->id));

        $stationQueueEntry = StationQueue::fromRequest($request);
        $this->em->persist($stationQueueEntry);

        $request->played_at = $expectedPlayTime;
        $this->em->persist($request);

        $event->setNextSongs($stationQueueEntry);
    }
}
