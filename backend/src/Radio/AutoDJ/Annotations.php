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
use App\Radio\Backend\Liquidsoap\AutoCueCacheKey;
use App\Utilities\Time;
use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final class Annotations implements EventSubscriberInterface
{
    use EntityManagerAwareTrait;

    public function __construct(
        private readonly StationQueueRepository $queueRepo,
        private readonly CustomFieldRepository $customFieldRepo,
        private readonly EventDispatcherInterface $eventDispatcher,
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
                ['annotateForLiquidsoap', 15],
                ['addComputedAutoCueValues', 12],
                ['annotatePlaylist', 10],
                ['annotateRequest', 5],
                ['postAnnotation', -10],
            ],
        ];
    }

    /**
     * Pulls the next song from the AutoDJ, dispatches the AnnotateNextSong event and returns the built result.
     */
    public function annotateNextSong(
        Station $station,
        bool $asAutoDj = false,
    ): string {
        $queueRow = $this->queueRepo->getNextToSendToAutoDj($station);

        if (null === $queueRow) {
            throw new RuntimeException('Queue is empty!');
        }

        $event = AnnotateNextSong::fromStationQueue($queueRow, $asAutoDj);
        $this->eventDispatcher->dispatch($event);

        return $event->buildAnnotations();
    }

    public function annotateSongPath(AnnotateNextSong $event): void
    {
        $media = $event->getMedia();
        if ($media instanceof StationMedia) {
            $event->setSongPath('media:' . ltrim($media->path, '/'));
        } else {
            $queue = $event->getQueue();
            if ($queue instanceof StationQueue) {
                $customUri = $queue->autodj_custom_uri;
                if (!empty($customUri)) {
                    $event->setSongPath($customUri);
                }
            }
        }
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
        $amplify = $this->getAmplifyAnnotation($metadata[Meta::AMPLIFY] ?? null);
        $cuePoints = CuePoints::fromMetadata($station, $metadata ?? [], $duration);

        // If only amplify is specified, return just it to use it in other AutoCue/amplify functions.
        if ($cuePoints === null) {
            return ($amplify === null)
                ? []
                : ['liq_amplify' => $amplify];
        }

        return [
            'azuracast_autocue' => true,
            'liq_amplify' => $amplify,
            'autocue_cue_in' => $cuePoints->cueIn,
            'autocue_cue_out' => $cuePoints->cueOut,
            'autocue_fade_in' => $cuePoints->fadeIn,
            'autocue_fade_out' => $cuePoints->fadeOut,
            'autocue_start_next' => $cuePoints->startNext,
        ];
    }

    /**
     * Liquidsoap expects amplify to be in dB.
     */
    private function getAmplifyAnnotation(mixed $amplify): ?string
    {
        if ($amplify === null) {
            return null;
        }

        $amplify = trim((string) $amplify);

        return str_ends_with($amplify, 'dB')
            ? $amplify
            : $amplify . ' dB';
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
