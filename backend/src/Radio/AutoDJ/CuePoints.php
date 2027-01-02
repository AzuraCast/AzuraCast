<?php

declare(strict_types=1);

namespace App\Radio\AutoDJ;

use App\Entity\Station;
use App\Entity\StationMedia;
use App\Entity\StationMediaMetadata as Meta;
use App\Utilities\Types;

/**
 * The cue and fade points Liquidsoap plays a track with.
 */
final readonly class CuePoints
{
    public function __construct(
        public float $cueIn,
        public float $cueOut,
        public float $fadeIn,
        public float $fadeOut,
        public ?float $startNext,
    ) {
    }

    /**
     * The cue points Liquidsoap plays the media with.
     * For files Liquidsoap re-analyses, the expired analysis is used as an estimate.
     */
    public static function forMedia(Station $station, StationMedia $media): ?self
    {
        $annotatedCuePoints = self::fromMetadata(
            $station,
            self::getAnnotatedValues($station, $media),
            $media->length
        );

        if ($annotatedCuePoints !== null) {
            return $annotatedCuePoints;
        }

        $computedAutoCue = $media->computed_auto_cue;

        return ($station->backend_config->enable_auto_cue && $computedAutoCue?->isComputedFor($media->mtime))
            ? self::fromMetadata($station, $computedAutoCue->values, $media->length)
            : null;
    }

    /**
     * The values Liquidsoap is annotated with, manual values are prioritized over computed ones.
     *
     * @return array<string, mixed>
     */
    public static function getAnnotatedValues(Station $station, StationMedia $media): array
    {
        return [
            ...self::getAnnotatedComputedValues($station, $media),
            ...array_filter(
                $media->extra_metadata->toArray() ?? [],
                fn(mixed $value): bool => $value !== null
            ),
        ];
    }

    /**
     * Computed values are only annotated with AutoCue enabled and while they are valid.
     *
     * @return array<string, float>
     */
    public static function getAnnotatedComputedValues(Station $station, StationMedia $media): array
    {
        $backendConfig = $station->backend_config;
        $computedAutoCue = $media->computed_auto_cue;

        return (
            $backendConfig->enable_auto_cue
            && $computedAutoCue?->isValidFor($media->mtime, $backendConfig->auto_cue_max_age_days)
        )
            ? $computedAutoCue->values
            : [];
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public static function fromMetadata(
        Station $station,
        array $metadata,
        float $duration,
    ): ?self {
        $cuePoints = array_filter(
            $metadata,
            fn(mixed $value, string $key): bool => $value !== null && $key !== Meta::AMPLIFY,
            ARRAY_FILTER_USE_BOTH
        );

        if (count($cuePoints) === 0) {
            return null;
        }

        // If cue_out is negative, it's relative to the end of the track;
        // recompute to be relative to the start.
        if (
            isset($cuePoints[Meta::CUE_OUT])
            && $cuePoints[Meta::CUE_OUT] < 0.0
        ) {
            $cueOut = abs($cuePoints[Meta::CUE_OUT]);

            if ($cueOut === 0.0) {
                unset($cuePoints[Meta::CUE_OUT]);
            }

            if ($cueOut > $duration) {
                unset($cuePoints[Meta::CUE_OUT]);
            } else {
                $cuePoints[Meta::CUE_OUT] = max(0, $duration - $cueOut);
            }
        }

        // cue_out must be less than track duration.
        if (
            isset($cuePoints[Meta::CUE_OUT])
            && $cuePoints[Meta::CUE_OUT] > $duration
        ) {
            unset($cuePoints[Meta::CUE_OUT]);
        }

        // cue_in must be less than track duration.
        if (
            isset($cuePoints[Meta::CUE_IN])
            && $cuePoints[Meta::CUE_IN] > $duration
        ) {
            unset($cuePoints[Meta::CUE_IN]);
        }

        if (count($cuePoints) === 0) {
            return null;
        }

        // Ensure default values for all cue points.
        $cuePoints[Meta::CUE_IN] ??= 0.0;
        $cuePoints[Meta::CUE_OUT] ??= $duration;

        // cue_out must always be greater than cue_in.
        if ($cuePoints[Meta::CUE_OUT] < $cuePoints[Meta::CUE_IN]) {
            $cuePoints[Meta::CUE_IN] = 0.0;
            $cuePoints[Meta::CUE_OUT] = $duration;
        }

        // start_next must be between cue_in and cue_out.
        if (isset($cuePoints[Meta::CROSS_START_NEXT])) {
            $startNext = $cuePoints[Meta::CROSS_START_NEXT];
            if (
                $startNext < $cuePoints[Meta::CUE_IN]
                || $startNext > $cuePoints[Meta::CUE_OUT]
            ) {
                unset($cuePoints[Meta::CROSS_START_NEXT]);
            }
        }

        $backendConfig = $station->backend_config;
        $defaultFade = $backendConfig->isCrossfadeEnabled()
            ? $backendConfig->crossfade
            : 0.0;

        return new self(
            cueIn: Types::float($cuePoints[Meta::CUE_IN]),
            cueOut: Types::float($cuePoints[Meta::CUE_OUT]),
            fadeIn: Types::float($cuePoints[Meta::FADE_IN] ?? $defaultFade),
            fadeOut: Types::float($cuePoints[Meta::FADE_OUT] ?? $defaultFade),
            startNext: Types::floatOrNull($cuePoints[Meta::CROSS_START_NEXT] ?? null),
        );
    }

    public function getLength(): float
    {
        return $this->cueOut - $this->cueIn;
    }

    /**
     * Seconds from cue-in until Liquidsoap begins the transition to the next track:
     * at start_next, or when the fade-out starts if that comes first.
     *
     * Liquidsoap ignores a fade-out longer than the cue-out.
     */
    public function getTimeUntilNextTrack(): float
    {
        $fadeOutStart = ($this->fadeOut > $this->cueOut)
            ? $this->cueOut
            : $this->cueOut - $this->fadeOut;

        return max(0.0, min($this->startNext ?? $fadeOutStart, $fadeOutStart) - $this->cueIn);
    }
}
