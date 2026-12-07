<?php

declare(strict_types=1);

namespace App\Radio\AutoDJ;

use App\Entity\SongHistory;
use App\Entity\Station;
use App\Entity\StationQueue;
use Carbon\CarbonImmutable;
use DateTimeInterface;

final class ExpectedPlayTime
{
    /**
     * Return the expected start of the next track, taking the crossfade overlap into account.
     * A track with cue points hands over at the point Liquidsoap starts the next track instead.
     */
    public static function afterTrack(
        Station $station,
        DateTimeInterface $trackStart,
        StationQueue|SongHistory $track
    ): CarbonImmutable {
        $trackStart = CarbonImmutable::instance($trackStart);

        $cuePoints = ($track->media !== null)
            ? CuePoints::forMedia($station, $track->media)
            : null;

        if ($cuePoints !== null) {
            return $trackStart->addSeconds($cuePoints->getTimeUntilNextTrack());
        }

        $duration = $track->duration ?? 1;

        $crossfade = $station->backend_config->getCrossfadeDuration();

        $nextTrackStart = $trackStart->addSeconds($duration);

        return ($duration >= $crossfade)
            ? $nextTrackStart->subMilliseconds((int) ($crossfade * 1000))
            : $nextTrackStart;
    }
}
