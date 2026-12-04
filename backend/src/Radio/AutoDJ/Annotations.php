<?php

declare(strict_types=1);

namespace App\Radio\AutoDJ;

use App\Container\EntityManagerAwareTrait;
use App\Entity\Repository\CustomFieldRepository;
use App\Entity\Repository\StationQueueRepository;
use App\Entity\Station;
use App\Entity\StationMedia;
use App\Entity\StationMediaMetadata as Meta;
use App\Entity\StationQueue;
use App\Entity\StationRequest;
use App\Event\Radio\AnnotateNextSong;
use App\Exception\RemoteUrlUnavailableException;
use App\Radio\AutoDJ\RemoteUrl\RemotePlayDuration;
use App\Radio\AutoDJ\RemoteUrl\RemotePlaylistPause;
use App\Radio\Backend\Liquidsoap\AutoCueCacheKey;
use App\Radio\Backend\Liquidsoap\RemoteProtocolUriBuilder;
use App\Utilities\Time;
use App\Utilities\Types;
use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final class Annotations implements EventSubscriberInterface
{
    use EntityManagerAwareTrait;

    private const int MAX_FAILED_REMOTE_ROWS = 2;

    public function __construct(
        private readonly StationQueueRepository $queueRepo,
        private readonly CustomFieldRepository $customFieldRepo,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly Queue $queue,
        private readonly RemoteProtocolUriBuilder $remoteProtocolUriBuilder,
        private readonly RemotePlayDuration $remotePlayDuration,
        private readonly RemotePlaylistPause $remotePlaylistPause,
    ) {
    }

    /**
     * @inheritDoc
     */
    public static function getSubscribedEvents(): array
    {
        return [
            AnnotateNextSong::class => [
                ['annotateSongPath', 20],
                ['annotateRemoteUrl', 20],
                ['annotateForLiquidsoap', 15],
                ['addComputedAutoCueValues', 12],
                ['annotatePlaylist', 10],
                ['annotateRequest', 5],
                ['postAnnotation', -10],
            ],
        ];
    }

    /**
     * Pulls the next song from the AutoDJ and dispatches the AnnotateNextSong event for it.
     * Unplayable remote URL rows are skipped for the AzuraCast AutoDJ.
     */
    public function annotateNextSong(
        Station $station,
        bool $asAutoDj = false,
    ): AnnotateNextSong {
        $failedRemoteRows = 0;

        while (true) {
            $queueRow = $this->queueRepo->getNextToSendToAutoDj($station);
            if ($queueRow === null) {
                throw new RuntimeException('Queue is empty!');
            }

            try {
                $event = AnnotateNextSong::fromStationQueue($queueRow, $asAutoDj);
                $this->eventDispatcher->dispatch($event);

                return $event;
            } catch (RemoteUrlUnavailableException $exception) {
                if (!$asAutoDj) {
                    throw $exception;
                }

                $this->remotePlaylistPause->discardFailedRow($queueRow, $exception->getMessage());
                $this->queue->rebuildUpcomingQueue($station);

                $failedRemoteRows++;
                if ($failedRemoteRows > self::MAX_FAILED_REMOTE_ROWS) {
                    throw $exception;
                }
            }
        }
    }

    public function annotateSongPath(AnnotateNextSong $event): void
    {
        $media = $event->getMedia();
        if ($media instanceof StationMedia) {
            $event->setSongPath('media:' . ltrim($media->path, '/'));
        }
    }

    /**
     * @throws RemoteUrlUnavailableException
     */
    public function annotateRemoteUrl(AnnotateNextSong $event): void
    {
        $queueRow = $event->getQueue();
        if ($queueRow === null || !$queueRow->is_remote) {
            return;
        }

        $playlist = $queueRow->playlist;
        if ($playlist !== null && $this->remotePlaylistPause->isActive($playlist)) {
            throw new RemoteUrlUnavailableException("The remote URL playlist \"{$playlist->name}\" is paused.");
        }

        $playForSeconds = $this->remotePlayDuration->forAnnotation($queueRow);

        $remoteProtocolUri = $this->remoteProtocolUriBuilder->build((string) $queueRow->autodj_custom_uri);

        if ($event->isAsAutoDj()) {
            $queueRow->duration = $playForSeconds;
        }

        $event->setSongPath($remoteProtocolUri);
        $event->addAnnotations([
            'title' => $queueRow->title,
            'artist' => $queueRow->artist,
            'duration' => $playForSeconds,
            'sq_id' => $queueRow->id,
            'liq_cue_out' => $playForSeconds,
            'liq_disable_autocue' => true,
        ]);
    }

    public function annotateForLiquidsoap(AnnotateNextSong $event): void
    {
        $media = $event->getMedia();
        if (null === $media) {
            return;
        }

        $station = $event->getStation();
        if (!$station->backend_type->isEnabled()) {
            return;
        }

        $duration = $media->length;

        $event->addAnnotations([
            'title' => $media->title,
            'artist' => $media->artist,
            'duration' => $duration,
            'song_id' => $media->song_id,
            'media_id' => $media->id,
            'sq_id' => $event->getQueue()?->id,
            ...$this->processAutocueAnnotations(
                $station,
                $media->extra_metadata->toArray(),
                $duration,
            ),
            ...$this->customFieldRepo->getCustomFields($media),
        ]);
    }

    public function addComputedAutoCueValues(AnnotateNextSong $event): void
    {
        $media = $event->getMedia();
        if (null === $media) {
            return;
        }

        $station = $event->getStation();
        if (!$station->backend_type->isEnabled()) {
            return;
        }

        if (!$station->backend_config->enable_auto_cue) {
            return;
        }

        $event->addAnnotations([
            'azuracast_cache_key' => (string) new AutoCueCacheKey($media->id, $media->mtime),
        ]);

        $computedValues = $this->getComputedAutoCueValues($media);
        if ($computedValues === null) {
            return;
        }

        $manualValues = array_filter(
            $media->extra_metadata->toArray() ?? [],
            fn(mixed $value): bool => $value !== null
        );

        $event->addAnnotations(
            $this->processAutocueAnnotations(
                $station,
                [...$computedValues, ...$manualValues],
                $media->length
            )
        );
    }

    /**
     * @param null|array<string, mixed> $metadata
     */
    private function processAutocueAnnotations(
        Station $station,
        ?array $metadata,
        float $duration,
    ): array {
        $annotations = array_filter(
            $metadata ?? [],
            fn($row) => $row !== null
        );

        if (0 === count($annotations)) {
            return [];
        }

        // If cue_out is negative, it's relative to the end of the track; recompute to be relative to the start.
        if (
            isset($annotations[Meta::CUE_OUT])
            && $annotations[Meta::CUE_OUT] < 0.0
        ) {
            $cueOut = abs($annotations[Meta::CUE_OUT]);

            if (0.0 === $cueOut) {
                unset($annotations[Meta::CUE_OUT]);
            }

            if ($cueOut > $duration) {
                unset($annotations[Meta::CUE_OUT]);
            } else {
                $annotations[Meta::CUE_OUT] = max(0, $duration - $cueOut);
            }
        }

        // cue_out must be less than track duration.
        if (
            isset($annotations[Meta::CUE_OUT])
            && $annotations[Meta::CUE_OUT] > $duration
        ) {
            unset($annotations[Meta::CUE_OUT]);
        }

        // cue_in must be less than track duration.
        if (
            isset($annotations[Meta::CUE_IN])
            && $annotations[Meta::CUE_IN] > $duration
        ) {
            unset($annotations[Meta::CUE_IN]);
        }

        if (0 === count($annotations)) {
            return [];
        }

        // Liquidsoap expects amplify to be in dB.
        if (isset($annotations[Meta::AMPLIFY])) {
            $amplify = trim((string) $annotations[Meta::AMPLIFY]);
            if (!str_ends_with($amplify, 'dB')) {
                $amplify .= ' dB';
            }

            $annotations[Meta::AMPLIFY] = $amplify;

            // If only amplify is specified, return just it to use it in other AutoCue/amplify functions.
            if (1 === count($annotations)) {
                return [
                    'liq_amplify' => $annotations[Meta::AMPLIFY],
                ];
            }
        }

        // Ensure default values for all annotations.
        $annotations[Meta::CUE_IN] ??= 0.0;
        $annotations[Meta::CUE_OUT] ??= $duration;

        // cue_out must always be greater than cue_in.
        if ($annotations[Meta::CUE_OUT] < $annotations[Meta::CUE_IN]) {
            $annotations[Meta::CUE_IN] = 0.0;
            $annotations[Meta::CUE_OUT] = $duration;
        }

        // start_next must be between cue_in and cue_out.
        if (isset($annotations[Meta::CROSS_START_NEXT])) {
            $startNext = $annotations[Meta::CROSS_START_NEXT];
            if (
                $startNext < $annotations[Meta::CUE_IN]
                || $startNext > $annotations[Meta::CUE_OUT]
            ) {
                unset($annotations[Meta::CROSS_START_NEXT]);
            }
        }

        $backendConfig = $station->backend_config;
        $defaultFade = $backendConfig->isCrossfadeEnabled()
            ? $backendConfig->crossfade
            : 0.0;

        $annotations[Meta::FADE_IN] ??= $defaultFade;
        $annotations[Meta::FADE_OUT] ??= $defaultFade;

        return [
            'azuracast_autocue' => true,
            'liq_amplify' => Types::stringOrNull($annotations[Meta::AMPLIFY] ?? null),
            'autocue_cue_in' => Types::float($annotations[Meta::CUE_IN]),
            'autocue_cue_out' => Types::float($annotations[Meta::CUE_OUT]),
            'autocue_fade_in' => Types::float($annotations[Meta::FADE_IN]),
            'autocue_fade_out' => Types::float($annotations[Meta::FADE_OUT]),
            'autocue_start_next' => Types::floatOrNull(
                $annotations[Meta::CROSS_START_NEXT] ?? null
            ),
        ];
    }

    public function annotatePlaylist(AnnotateNextSong $event): void
    {
        $playlist = $event->getPlaylist();
        if (null === $playlist) {
            return;
        }

        $event->addAnnotations([
            'playlist_id' => $playlist->id,
        ]);

        if ($playlist->is_jingle) {
            $event->addAnnotations([
                'jingle_mode' => 'true',
            ]);
        }
    }

    public function annotateRequest(AnnotateNextSong $event): void
    {
        $request = $event->getRequest();
        if ($request instanceof StationRequest) {
            $event->addAnnotations([
                'request_id' => $request->id,
            ]);
        }
    }

    public function postAnnotation(AnnotateNextSong $event): void
    {
        if (!$event->isAsAutoDj()) {
            return;
        }

        $queueRow = $event->getQueue();
        if ($queueRow instanceof StationQueue) {
            $queueRow->sent_to_autodj = true;
            $queueRow->timestamp_cued = Time::nowUtc();
            $this->em->persist($queueRow);
            $this->em->flush();
        }
    }

    /**
     * @return ?array<string, float>
     */
    private function getComputedAutoCueValues(StationMedia $media): ?array
    {
        $computedAutoCue = $media->computed_auto_cue;
        if ($computedAutoCue === null || !$computedAutoCue->isValidFor($media->mtime)) {
            return null;
        }

        return $computedAutoCue->values;
    }
}
