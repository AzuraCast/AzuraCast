<?php

declare(strict_types=1);

namespace App\Radio\AutoDJ;

use App\Entity\Station;
use Carbon\CarbonImmutable;
use DateTimeInterface;

final class ExpectedPlayTime
{
    /**
     * Return the expected start of the next track, taking the crossfade overlap into account.
     */
    public static function afterTrack(
        Station $station,
        DateTimeInterface $playTime,
        ?float $duration
    ): CarbonImmutable {
        $duration ??= 1;

        $crossfade = $station->backend_config->getCrossfadeDuration();

        $nextPlayTime = CarbonImmutable::instance($playTime)->addSeconds($duration);

        return ($duration >= $crossfade)
            ? $nextPlayTime->subMilliseconds((int) ($crossfade * 1000))
            : $nextPlayTime;
    }
}
