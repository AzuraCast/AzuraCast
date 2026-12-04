<?php

declare(strict_types=1);

namespace App\Tests\AutoDJ;

use App\Exception\RemoteUrlUnavailableException;
use App\Radio\AutoDJ\RemoteUrl\RemoteStreamProbe;
use Mockery;

/**
 * Needs DG\BypassFinals configured & enabled to mock RemoteStreamProbe due to it being marked as final readonly
 */
final class FakeRemoteStreamProbe
{
    /**
     * @param list<string> $unplayableUrls
     */
    public static function create(array $unplayableUrls = []): RemoteStreamProbe
    {
        $probe = Mockery::mock(RemoteStreamProbe::class);

        $probe->allows('assertPlayable')->andReturnUsing(
            static function (string $finalUrl) use ($unplayableUrls): void {
                if (in_array($finalUrl, $unplayableUrls, true)) {
                    throw new RemoteUrlUnavailableException("The fake probe rejects \"{$finalUrl}\".");
                }
            }
        );

        return $probe;
    }
}
