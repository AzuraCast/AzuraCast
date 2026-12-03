<?php

declare(strict_types=1);

namespace App\Tests\AutoDJ;

use App\Exception\RemoteUrlUnavailableException;
use App\Radio\AutoDJ\RemoteUrl\RemoteUrlResolver;
use Mockery;

/**
 * Needs DG\BypassFinals configured & enabled to mock RemoteUrlResolver due to it being marked as final readonly
 */
final class FakeRemoteUrlResolver
{
    /**
     * @param array<string, string> $remoteBodies Keyed by playlist URL
     */
    public static function create(array $remoteBodies): RemoteUrlResolver
    {
        $resolver = Mockery::mock(RemoteUrlResolver::class);

        $resolver->allows('resolveFinalUrl')->andReturnUsing(
            static fn(string $url): string => $url
        );

        $resolver->allows('fetchPlaylistBody')->andReturnUsing(
            static fn(string $finalUrl): string => $remoteBodies[$finalUrl]
                ?? throw new RemoteUrlUnavailableException("No remote body for \"{$finalUrl}\" in the scenario.")
        );

        return $resolver;
    }
}
