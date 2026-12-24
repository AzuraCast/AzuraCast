<?php

declare(strict_types=1);

namespace App\Radio\Remote;

use App\Cache\AzuraRelayCache;
use App\Container\EnvironmentAwareTrait;
use App\Container\SettingsAwareTrait;
use App\Entity\Relay;
use App\Entity\Repository\SettingsRepository;
use App\Entity\StationRemote;
use App\Nginx\CustomUrls;
use App\Service\GuzzleFactory;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Uri;
use InvalidArgumentException;
use NowPlaying\Enums\AdapterTypes;
use NowPlaying\Result\Result;
use Psr\Log\LoggerInterface;

final class AzuraRelay extends AbstractRemote
{
    use EnvironmentAwareTrait;
    use SettingsAwareTrait;

    public function __construct(
        LoggerInterface $logger,
        SettingsRepository $settingsRepo,
        GuzzleFactory $guzzleFactory,
        private readonly AzuraRelayCache $azuraRelayCache
    ) {
        parent::__construct(
            logger: $logger,
            settingsRepo: $settingsRepo,
            guzzleFactory: $guzzleFactory
        );
    }

    public function getNowPlayingAsync(StationRemote $remote, bool $includeClients = false): PromiseInterface
    {
        $station = $remote->station;
        $relay = $remote->relay;

        if (!$relay instanceof Relay) {
            throw new InvalidArgumentException('AzuraRelay remote must have a corresponding relay.');
        }

        $npRawRelay = $this->azuraRelayCache->getForRelay($relay);

        if (isset($npRawRelay[$station->id][$remote->mount])) {
            $npRaw = $npRawRelay[$station->id][$remote->mount];

            $result = Result::fromArray($npRaw);

            if (!empty($result->clients)) {
                foreach ($result->clients as $client) {
                    $client->mount = 'remote_' . $remote->id;
                }
            }

            $this->logger->debug(
                'Response for remote relay',
                ['remote' => $remote->display_name, 'response' => $result]
            );

            $remote->listeners_total = $result->listeners->total;
            $remote->listeners_unique = $result->listeners->unique ?? 0;
            $this->em->persist($remote);

            return Create::promiseFor($result);
        }

        return Create::promiseFor(null);
    }

    protected function getAdapterType(): AdapterTypes
    {
        // Not used for this adapter.
        return AdapterTypes::Icecast;
    }

    /**
     * @inheritDoc
     */
    public function getPublicUrl(StationRemote $remote): string
    {
        $station = $remote->station;
        $relay = $remote->relay;

        if (!$relay instanceof Relay) {
            throw new InvalidArgumentException('AzuraRelay remote must have a corresponding relay.');
        }

        $baseUrl = new Uri(rtrim($relay->base_url, '/'));

        $useRadioProxy = $this->readSettings()->use_radio_proxy;

        if ($useRadioProxy || 'https' === $baseUrl->getScheme()) {
            // Web proxy support.
            return (string)$baseUrl
                ->withPath($baseUrl->getPath() . CustomUrls::getListenUrl($station) . $remote->mount);
        }

        // Remove port number and other decorations.
        return (string)$baseUrl
            ->withPort($station->frontend_config->port)
            ->withPath($remote->mount ?? '');
    }
}
