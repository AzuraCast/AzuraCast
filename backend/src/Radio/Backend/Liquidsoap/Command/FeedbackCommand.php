<?php

declare(strict_types=1);

namespace App\Radio\Backend\Liquidsoap\Command;

use App\Cache\NowPlayingCache;
use App\Container\EntityManagerAwareTrait;
use App\Entity\Enums\PlaylistSources;
use App\Entity\Repository\SongHistoryRepository;
use App\Entity\Repository\StationPlaylistMediaRepository;
use App\Entity\Repository\StationPlaylistRepository;
use App\Entity\Repository\StationQueueRepository;
use App\Entity\Song;
use App\Entity\SongHistory;
use App\Entity\Station;
use App\Entity\StationMedia;
use App\Entity\StationPlaylist;
use App\Entity\StationQueue;
use App\Radio\AutoDJ\Queue;
use App\Radio\AutoDJ\RemoteUrl\RemotePlayDuration;
use App\Utilities\Time;
use App\Utilities\Types;
use Psr\SimpleCache\CacheInterface;
use RuntimeException;

final class FeedbackCommand extends AbstractCommand
{
    use EntityManagerAwareTrait;

    private const int LAST_REMOTE_QUEUE_ROW_TTL_SECONDS = 86400;

    public function __construct(
        private readonly StationQueueRepository $queueRepo,
        private readonly StationPlaylistRepository $playlistRepo,
        private readonly StationPlaylistMediaRepository $spmRepo,
        private readonly SongHistoryRepository $historyRepo,
        private readonly NowPlayingCache $nowPlayingCache,
        private readonly CacheInterface $cache,
        private readonly Queue $queue,
        private readonly RemotePlayDuration $remotePlayDuration
    ) {
    }

    protected function doRun(
        Station $station,
        bool $asAutoDj = false,
        array $payload = []
    ): bool {
        if (!$asAutoDj) {
            return false;
        }

        // Process Liquidsoap list.assoc to JSON mapping
        $payload = array_map(
            fn($dataVal) => match (true) {
                'true' === $dataVal || 'false' === $dataVal => Types::bool(
                    $dataVal,
                    false,
                    true
                ),
                is_numeric($dataVal) => Types::float($dataVal),
                default => $dataVal
            },
            $payload
        );

        $previousSong = $station->current_song;

        // Process extra metadata sent by Liquidsoap (if it exists).
        $historyRow = $this->getSongHistory($station, $payload);
        $this->em->persist($historyRow);

        $this->historyRepo->changeCurrentSong($station, $historyRow);
        $this->em->flush();

        if ($this->hasRemoteItemEndedEarly($previousSong)) {
            $this->queue->rebuildUpcomingQueue($station);
        }

        $this->nowPlayingCache->forceUpdate($station);
        return true;
    }

    private function getSongHistory(
        Station $station,
        array $payload
    ): SongHistory {
        if (empty($payload['media_id'])) {
            return $this->getSongHistoryWithoutMedia($station, $payload);
        }

        $media = $this->em->find(StationMedia::class, $payload['media_id']);
        if (!$media instanceof StationMedia) {
            throw new RuntimeException('Media ID does not exist for station.');
        }

        if (!$this->historyRepo->isDifferentFromCurrentSong($station, $media)) {
            throw new RuntimeException('Song is not different from current song.');
        }

        if (!empty($payload['sq_id'])) {
            $sq = $this->em->find(StationQueue::class, $payload['sq_id']);
        } else {
            $sq = $this->queueRepo->findRecentlyCuedSong($station, $media);

            if (null !== $sq) {
                // If there's an existing record, ensure it has all the proper metadata.
                if (null === $sq->media) {
                    $sq->media = $media;
                }

                if (!empty($payload['playlist_id']) && null === $sq->playlist) {
                    $playlist = $this->em->find(StationPlaylist::class, $payload['playlist_id']);
                    if ($playlist instanceof StationPlaylist) {
                        $sq->playlist = $playlist;
                    }
                }

                $this->em->persist($sq);
                $this->em->flush();
            }
        }

        if (null !== $sq) {
            $this->queueRepo->trackPlayed($station, $sq);
            return SongHistory::fromQueue($sq);
        }

        $history = new SongHistory($station, $media);
        $history->media = $media;

        if (!empty($payload['playlist_id'])) {
            $playlist = $this->em->find(StationPlaylist::class, $payload['playlist_id']);
            if ($playlist instanceof StationPlaylist) {
                $history->playlist = $playlist;

                $spm = $this->spmRepo->findByPlaylistAndMedia($playlist, $media);
                if ($spm !== null) {
                    $spm->played();
                    $this->em->persist($spm);
                    $this->em->flush();

                    if ($this->spmRepo->isQueueEmpty($playlist)) {
                        $this->spmRepo->resetQueue($playlist);
                    }
                }
            }
        }

        return $history;
    }

    private function getSongHistoryWithoutMedia(
        Station $station,
        array $payload
    ): SongHistory {
        $remoteQueueRow = $this->findRemoteQueueRow($station, $payload);
        if ($remoteQueueRow !== null) {
            return $this->getRemoteSongHistory($station, $remoteQueueRow);
        }

        if (empty($payload['artist']) && empty($payload['title'])) {
            throw new RuntimeException('No payload provided.');
        }

        $newSong = Song::createFromArray([
            'artist' => $payload['artist'] ?? '',
            'title' => $payload['title'] ?? '',
        ]);

        if (!$this->historyRepo->isDifferentFromCurrentSong($station, $newSong)) {
            throw new RuntimeException('Song is not different from current song.');
        }

        $history = new SongHistory(
            $station,
            $newSong
        );

        $history->playlist = $this->findStationPlaylist($station, $payload);

        return $history;
    }

    private function findRemoteQueueRow(Station $station, array $payload): ?StationQueue
    {
        $queueRowId = Types::intOrNull($payload['sq_id'] ?? null);
        if ($queueRowId === null) {
            return null;
        }

        $queueRow = $this->queueRepo->findForStation($queueRowId, $station);

        return ($queueRow !== null && $queueRow->is_remote) ? $queueRow : null;
    }

    private function getRemoteSongHistory(Station $station, StationQueue $remoteQueueRow): SongHistory
    {
        // Consecutive items of a remote URL playlist have the same title but different queue rows
        $cacheKey = "liquidsoap_feedback.remote_sq_id.{$station->id}";
        if ($this->cache->get($cacheKey) === $remoteQueueRow->id) {
            throw new RuntimeException('Remote URL item is already the current song.');
        }

        $this->cache->set(
            $cacheKey,
            $remoteQueueRow->id,
            self::LAST_REMOTE_QUEUE_ROW_TTL_SECONDS
        );

        $this->queueRepo->trackPlayed($station, $remoteQueueRow);

        return SongHistory::fromQueue($remoteQueueRow);
    }

    private function findStationPlaylist(Station $station, array $payload): ?StationPlaylist
    {
        $playlistId = Types::intOrNull($payload['playlist_id'] ?? null);
        if ($playlistId === null) {
            return null;
        }

        return $this->playlistRepo->findForStation($playlistId, $station);
    }

    private function hasRemoteItemEndedEarly(?SongHistory $previousSong): bool
    {
        $playlist = $previousSong?->playlist;
        if ($playlist === null || $playlist->source !== PlaylistSources::RemoteUrl) {
            return false;
        }

        if ($previousSong->duration === null) {
            return false;
        }

        $now = Time::nowUtc();
        $plannedEndTimestamp = $previousSong->timestamp_start->getTimestamp() + (int) $previousSong->duration;

        return ($plannedEndTimestamp - $now->getTimestamp()) > RemotePlayDuration::MIN_PLAY_SECONDS
            && $this->remotePlayDuration->hasScheduleBlockWithMinimumPlayTimeAt($playlist, $now);
    }
}
