<?php

declare(strict_types=1);

namespace App\Radio\Remote;

use App\Container\EntityManagerAwareTrait;
use App\Entity\Repository\SettingsRepository;
use App\Entity\StationRemote;
use App\Service\GuzzleFactory;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\HttpFactory;
use NowPlaying\AdapterFactory;
use NowPlaying\Enums\AdapterTypes;
use NowPlaying\Result\Result;
use Psr\Log\LoggerInterface;

abstract class AbstractRemote
{
    use EntityManagerAwareTrait;

    protected readonly Client $userUrlHttpClient;

    protected readonly AdapterFactory $adapterFactory;

    public function __construct(
        protected readonly LoggerInterface $logger,
        SettingsRepository $settingsRepo,
        GuzzleFactory $guzzleFactory
    ) {
        $settings = $settingsRepo->readSettings();

        $this->userUrlHttpClient = $settings->filter_local_user_urls
            ? $guzzleFactory->buildUserUrlClient(context: 'Remote Relay')
            : $guzzleFactory->buildClient();

        $httpFactory = new HttpFactory();
        $this->adapterFactory = new AdapterFactory(
            $httpFactory,
            $httpFactory,
            $this->userUrlHttpClient,
            $logger
        );
    }

    public function getNowPlayingAsync(
        StationRemote $remote,
        bool $includeClients = false
    ): PromiseInterface {
        $adapterType = $this->getAdapterType();

        $npAdapter = $this->adapterFactory->getAdapter(
            $adapterType,
            $remote->url
        );

        $npAdapter->setAdminPassword($remote->admin_password);

        return $npAdapter->getNowPlayingAsync($remote->mount, $includeClients)->then(
            function (Result $result) use ($remote) {
                if (!empty($result->clients)) {
                    foreach ($result->clients as $client) {
                        $client->mount = 'remote_' . $remote->id;
                    }
                }

                $this->logger->debug('NowPlaying adapter response', ['response' => $result]);

                $remote->listeners_total = $result->listeners->total;
                $remote->listeners_unique = $result->listeners->unique ?? 0;
                $this->em->persist($remote);

                return $result;
            }
        );
    }

    abstract protected function getAdapterType(): AdapterTypes;

    /**
     * Return the likely "public" listen URL for the remote.
     *
     * @param StationRemote $remote
     */
    public function getPublicUrl(StationRemote $remote): string
    {
        $customListenUrl = $remote->custom_listen_url;

        return (!empty($customListenUrl))
            ? $customListenUrl
            : $this->getRemoteUrl($remote, $remote->mount);
    }

    /**
     * Format and return a URL for the remote path.
     *
     * @param StationRemote $remote
     * @param string|null $customPath
     */
    protected function getRemoteUrl(StationRemote $remote, ?string $customPath = null): string
    {
        $uri = $remote->getUrlAsUri();

        if (!empty($customPath)) {
            return (string)$uri->withPath(
                rtrim($uri->getPath(), '/')
                . '/'
                . ltrim($customPath, '/')
            );
        }

        return (string)$uri;
    }
}
