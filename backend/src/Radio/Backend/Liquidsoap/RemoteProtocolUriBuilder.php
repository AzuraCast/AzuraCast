<?php

declare(strict_types=1);

namespace App\Radio\Backend\Liquidsoap;

use App\Entity\StationPlaylist;
use App\Exception\RemoteUrlUnavailableException;
use App\Radio\AutoDJ\RemoteUrl\RemoteStreamProbe;
use App\Radio\AutoDJ\RemoteUrl\RemoteUrlResolver;

final readonly class RemoteProtocolUriBuilder
{
    public function __construct(
        private RemoteUrlResolver $remoteUrlResolver,
        private RemoteStreamProbe $remoteStreamProbe,
    ) {
    }

    /**
     * Uses the URL that the remote URL potentially redirects to.
     *
     * Throws if that URL is not playable or the `remote:` protocol in azuracast.liq would reject it.
     *
     * @throws RemoteUrlUnavailableException
     */
    public function build(string $remoteUrl): string
    {
        $finalUrl = $this->remoteUrlResolver->resolveFinalUrl($remoteUrl);
        $this->remoteStreamProbe->assertPlayable($finalUrl);

        return self::toRemoteProtocolUri($finalUrl);
    }

    /**
     * @throws RemoteUrlUnavailableException
     */
    private static function toRemoteProtocolUri(string $finalUrl): string
    {
        // Guzzle keeps "'" unencoded, but the ffconcat pointer file quotes the URL with it
        $url = str_replace("'", '%27', $finalUrl);

        if (!StationPlaylist::isValidRemoteUrl($url)) {
            throw new RemoteUrlUnavailableException("The remote URL \"{$url}\" can't be passed to Liquidsoap.");
        }

        return "remote:{$url}";
    }
}
