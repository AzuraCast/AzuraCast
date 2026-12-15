<?php

declare(strict_types=1);

namespace App\Entity\Repository;

use App\Entity\Api\StationPlaylistQueue;
use App\Entity\Station;
use App\Entity\StationMedia;
use App\Entity\StationPlaylist;
use App\Entity\StationPlaylistMedia;
use App\Entity\StationRequest;
use App\Radio\AutoDJ;
use App\Radio\AutoDJ\RecentSongHistory;
use App\Utilities\Time;
use DateTimeImmutable;
use Exception as PhpException;
use Psr\Cache\CacheItemPoolInterface;

/**
 * @extends AbstractStationBasedRepository<StationRequest>
 */
final class StationRequestRepository extends AbstractStationBasedRepository
{
    protected string $entityClass = StationRequest::class;

    private const int REQUESTABLE_PLAYLISTS_CACHE_SECONDS = 60;

    public function __construct(
        private readonly AutoDJ\DuplicatePrevention $duplicatePrevention,
        private readonly AutoDJ\Scheduler $scheduler,
        private readonly CacheItemPoolInterface $psr6Cache,
    ) {
    }

    public function getPendingRequest(int|string $id, Station $station): ?StationRequest
    {
        return $this->repository->findOneBy(
            [
                'id' => $id,
                'station' => $station,
                'played_at' => 0,
            ]
        );
    }

    public function clearPendingRequests(Station $station): void
    {
        $this->em->createQuery(
            <<<'DQL'
                DELETE FROM App\Entity\StationRequest sr
                WHERE sr.station = :station
                AND sr.played_at IS NULL
            DQL
        )->setParameter('station', $station)
            ->execute();
    }

    /**
     * Cached for a minute to prevent expensive computations since it is used on public pages.
     *
     * @return int[]
     */
    public function getRequestablePlaylistIds(Station $station): array
    {
        $cacheItem = $this->psr6Cache->getItem('station_' . $station->id . '_requestable_playlists');

        if (!$cacheItem->isHit()) {
            // Same instant for all playlists
            $now = Time::nowUtc();

            $cacheItem->set(
                $station->playlists
                    ->filter(
                        fn(StationPlaylist $playlist): bool => $this->scheduler->isPlaylistRequestableNow(
                            $playlist,
                            $now
                        )
                    )
                    ->map(static fn(StationPlaylist $playlist): int => $playlist->id)
                    ->getValues()
            )->expiresAfter(self::REQUESTABLE_PLAYLISTS_CACHE_SECONDS);

            $this->psr6Cache->save($cacheItem);
        }

        return $cacheItem->get();
    }

    public function isTrackRequestableNow(StationMedia $media, Station $station): bool
    {
        return array_intersect(
            $media->playlists
                ->map(static fn(StationPlaylistMedia $playlistItem): int => $playlistItem->playlist->id)
                ->getValues(),
            $this->getRequestablePlaylistIds($station)
        ) !== [];
    }

    /**
     * Check if the song is already enqueued as a request.
     */
    public function isTrackPending(StationMedia $media, Station $station): bool
    {
        $pendingRequestThreshold = Time::nowUtc()->subMinutes(10);

        try {
            $pendingRequest = $this->em->createQuery(
                <<<'DQL'
                    SELECT sr.timestamp
                    FROM App\Entity\StationRequest sr
                    WHERE sr.track = :track
                    AND sr.station = :station
                    AND (sr.timestamp >= :threshold OR sr.played_at IS NULL)
                    ORDER BY sr.timestamp DESC
                DQL
            )->setParameter('track', $media)
                ->setParameter('station', $station)
                ->setParameter('threshold', $pendingRequestThreshold)
                ->setMaxResults(1)
                ->getSingleScalarResult();
        } catch (PhpException) {
            return false;
        }

        return ($pendingRequest > 0);
    }

    /**
     * All currently playable requests in playout order.
     *
     * @param ?RecentSongHistory $additionalSongHistory Additional history that requests must not duplicate
     *
     * @return list<StationRequest>
     */
    public function getPlayableRequests(
        Station $station,
        ?DateTimeImmutable $now = null,
        ?RecentSongHistory $additionalSongHistory = null
    ): array {
        $tz = $station->getTimezoneObject();
        $now = Time::nowInTimezone($tz, $now);

        // Look up all requests that have at least waited as long as the threshold.
        $requests = $this->em->createQuery(
            <<<'DQL'
                SELECT sr, sm
                FROM App\Entity\StationRequest sr JOIN sr.track sm
                WHERE sr.played_at IS NULL
                AND sr.station = :station
                ORDER BY sr.skip_delay DESC, sr.id ASC
            DQL
        )->setParameter('station', $station)
            ->execute();

        $recentlyPlayed = $this->getRecentlyPlayedTracks($station);
        $additionalSongHistory ??= new RecentSongHistory();

        return array_values(array_filter(
            $requests,
            fn(StationRequest $request): bool => $request->shouldPlayNow($now)
                && !$this->isDuplicateOfPlayedTrack($request->track, $recentlyPlayed)
                && !$this->isDuplicateOfPlayedTrack(
                    $request->track,
                    $additionalSongHistory->playedTracks,
                    $additionalSongHistory->artistPlayedTracks
                )
        ));
    }

    /**
     * @param ?RecentSongHistory $additionalSongHistory Additional history that requests must not duplicate
     */
    public function getNextPlayableRequest(
        Station $station,
        ?DateTimeImmutable $now = null,
        ?RecentSongHistory $additionalSongHistory = null
    ): ?StationRequest {
        return $this->getPlayableRequests($station, $now, $additionalSongHistory)[0] ?? null;
    }

    /**
     * Check the most recent song history.
     */
    public function hasPlayedRecently(StationMedia $media, Station $station): bool
    {
        return $this->isDuplicateOfPlayedTrack($media, $this->getRecentlyPlayedTracks($station));
    }

    /**
     * Song history rows within the station's request threshold.
     *
     * @return mixed[]
     */
    private function getRecentlyPlayedTracks(Station $station): array
    {
        $lastPlayThresholdMins = $station->request_threshold ?? 15;

        if ($lastPlayThresholdMins === 0) {
            return [];
        }

        $lastPlayThreshold = Time::nowUtc()->subMinutes($lastPlayThresholdMins);

        return $this->em->createQuery(
            <<<'DQL'
                SELECT sh FROM App\Entity\SongHistory sh
                WHERE sh.station = :station
                AND sh.timestamp_start >= :threshold
                ORDER BY sh.timestamp_start DESC
            DQL
        )->setParameter('station', $station)
            ->setParameter('threshold', $lastPlayThreshold)
            ->getArrayResult();
    }

    /**
     * @param mixed[] $playedTracks
     * @param ?mixed[] $artistPlayedTracks
     */
    private function isDuplicateOfPlayedTrack(
        StationMedia $media,
        array $playedTracks,
        ?array $artistPlayedTracks = null
    ): bool {
        if ($playedTracks === [] && ($artistPlayedTracks ?? []) === []) {
            return false;
        }

        $eligibleTrack = new StationPlaylistQueue();
        $eligibleTrack->media_id = $media->id;
        $eligibleTrack->song_id = $media->song_id;
        $eligibleTrack->title = $media->title ?? '';
        $eligibleTrack->artist = $media->artist ?? '';

        return $this->duplicatePrevention->getDistinctTrack(
            [$eligibleTrack],
            $playedTracks,
            $artistPlayedTracks
        ) === null;
    }
}
