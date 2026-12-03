<?php

declare(strict_types=1);

namespace App\Radio\Backend\Liquidsoap\Command;

use App\Entity\Enums\PlaylistRemoteTypes;
use App\Entity\Enums\PlaylistSources;
use App\Entity\Enums\PlaylistTypes;
use App\Entity\Repository\StationPlaylistRepository;
use App\Entity\Station;
use App\Entity\StationPlaylist;
use App\Entity\StationSchedule;
use App\Event\Radio\AnnotateNextSong;
use App\Exception\RemoteUrlUnavailableException;
use App\Radio\AutoDJ\RemoteUrl\RemotePlaylistEntryProvider;
use App\Radio\AutoDJ\RemoteUrl\RemotePlaylistPause;
use App\Radio\Backend\Liquidsoap\RemoteProtocolUriBuilder;
use App\Utilities\Types;
use InvalidArgumentException;
use LogicException;
use Psr\EventDispatcher\EventDispatcherInterface;

final class NextRemoteUrlCommand extends AbstractCommand
{
    public function __construct(
        private readonly StationPlaylistRepository $playlistRepo,
        private readonly RemotePlaylistEntryProvider $remotePlaylistEntryProvider,
        private readonly RemoteProtocolUriBuilder $remoteProtocolUriBuilder,
        private readonly RemotePlaylistPause $remotePlaylistPause,
        private readonly EventDispatcherInterface $eventDispatcher
    ) {
    }

    /**
     * @return array{uri: ?string}
     */
    protected function doRun(
        Station $station,
        bool $asAutoDj = false,
        array $payload = []
    ): array {
        if (!$asAutoDj) {
            return ['uri' => null];
        }

        $playlist = $this->getRemotePlaylist($station, $payload);

        if ($this->remotePlaylistPause->isActive($playlist)) {
            return ['uri' => null];
        }

        try {
            $remoteProtocolUri = $this->getRemoteProtocolUri($playlist);
        } catch (RemoteUrlUnavailableException $exception) {
            $this->remotePlaylistPause->pauseAfterFailure($playlist, $exception->getMessage());

            return ['uri' => null];
        }

        return ['uri' => $this->annotateRemoteProtocolUri($station, $playlist, $remoteProtocolUri)];
    }

    private function getRemotePlaylist(Station $station, array $payload): StationPlaylist
    {
        $playlistId = Types::intOrNull($payload['playlist_id'] ?? null);
        $playlist = ($playlistId !== null)
            ? $this->playlistRepo->findForStation($playlistId, $station)
            : null;

        if (
            $playlist === null
            || !$playlist->is_enabled
            || $playlist->source !== PlaylistSources::RemoteUrl
        ) {
            throw new InvalidArgumentException('The station has no enabled remote URL playlist with this ID.');
        }

        if (!$station->backend_config->use_manual_autodj && $playlist->type !== PlaylistTypes::Advanced) {
            throw new LogicException('This remote URL playlist is played through the AutoDJ queue.');
        }

        return $playlist;
    }

    /**
     * @throws RemoteUrlUnavailableException
     */
    private function getRemoteProtocolUri(StationPlaylist $playlist): string
    {
        $sourceUrl = ($playlist->remote_type === PlaylistRemoteTypes::Playlist)
            ? $this->remotePlaylistEntryProvider->consumeNextEntry($playlist)->url
            : (string) $playlist->remote_url;

        return $this->remoteProtocolUriBuilder->build($sourceUrl);
    }

    private function annotateRemoteProtocolUri(
        Station $station,
        StationPlaylist $playlist,
        string $remoteProtocolUri
    ): string {
        $event = new AnnotateNextSong(
            station: $station,
            playlist: $playlist,
            asAutoDj: true
        );

        $event->setSongPath($remoteProtocolUri);
        $event->addAnnotations([
            'title' => $playlist->name,
            'liq_disable_autocue' => true,
            ...$this->getPlayLengthAnnotations($playlist),
        ]);

        $this->eventDispatcher->dispatch($event);

        return $event->buildAnnotations();
    }

    /**
     * @return array<string, float>
     */
    private function getPlayLengthAnnotations(StationPlaylist $playlist): array
    {
        // Liquidsoap stops the stream when the schedule block ends.
        if ($playlist->type === PlaylistTypes::Standard && $this->hasScheduleBlock($playlist)) {
            return [];
        }

        $playSeconds = (float) ($playlist->remote_play_minutes * 60);

        return [
            'liq_cue_out' => $playSeconds,
            'duration' => $playSeconds,
        ];
    }

    private function hasScheduleBlock(StationPlaylist $playlist): bool
    {
        return $playlist->schedule_items->exists(
            static fn(int $key, StationSchedule $scheduleItem): bool => !$scheduleItem->isPlayOnce()
        );
    }
}
