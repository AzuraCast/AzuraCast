<?php

declare(strict_types=1);

namespace App\Webhook\Connector;

use App\Entity\Api\NowPlaying\NowPlaying;
use App\Entity\Repository\ListenerRepository;
use App\Entity\Repository\SettingsRepository;
use App\Entity\Station;
use App\Entity\StationWebhook;
use App\Http\RouterInterface;
use App\Service\GuzzleFactory;
use App\Utilities\Time;
use App\Utilities\Types;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\RequestOptions;
use Psr\Http\Message\UriInterface;

final class MatomoAnalytics extends AbstractConnector
{
    public function __construct(
        SettingsRepository $settingsRepository,
        GuzzleFactory $guzzleFactory,
        private readonly RouterInterface $router,
        private readonly ListenerRepository $listenerRepo
    ) {
        parent::__construct(
            settingsRepository: $settingsRepository,
            guzzleFactory: $guzzleFactory
        );
    }

    protected function webhookShouldTrigger(StationWebhook $webhook, array $triggers = []): bool
    {
        return true;
    }

    /**
     * @inheritDoc
     */
    public function dispatch(
        Station $station,
        StationWebhook $webhook,
        NowPlaying $np,
        array $triggers
    ): void {
        $config = $webhook->config ?? [];

        $matomoUrl = Types::stringOrNull($config['matomo_url'] ?? null, true);
        $siteId = Types::intOrNull($config['site_id']);

        if (null === $siteId || null === $matomoUrl) {
            throw $this->incompleteConfigException($webhook);
        }

        // Get listen URLs for each mount point.
        $radioPort = $station->frontend_config->port;

        $baseUri = $this->router->getBaseUrl();

        $mountUrls = [];
        $mountNames = [];
        foreach ($station->mounts as $mount) {
            $mountUrl = $baseUri->withPath('/radio/' . $radioPort . $mount->name);
            $mountUrls[$mount->id] = (string)$mountUrl;
            $mountNames[$mount->id] = (string)$mount;
        }

        $remoteUrls = [];
        $remoteNames = [];
        foreach ($station->remotes as $remote) {
            $remoteUrl = $baseUri->withPath('/radio/remote' . $remote->mount);
            $remoteUrls[$remote->id] = (string)$remoteUrl;
            $remoteNames[$remote->id] = (string)$remote;
        }

        // Build Matomo URI
        $apiUrl = new Uri($matomoUrl)->withPath('/matomo.php');

        $apiToken = Types::stringOrNull($config['token'], true);

        $stationName = $station->name;

        // Get all current listeners
        $liveListeners = $this->listenerRepo->iterateLiveListenersArray($station);

        $webhookLastSentUnix = Types::intOrNull($webhook->getMetadataKey($webhook::LAST_SENT_TIMESTAMP_KEY));
        $webhookLastSent = (null !== $webhookLastSentUnix)
            ? CarbonImmutable::createFromTimestamp($webhookLastSentUnix, Time::getUtc())
            : null;

        $i = 0;
        $entries = [];

        foreach ($liveListeners as $listener) {
            $listenerUrl = null;
            $streamName = 'Stream';

            if (!empty($listener['mount_id'])) {
                $listenerUrl = $mountUrls[$listener['mount_id']] ?? null;
                $streamName = $mountNames[$listener['mount_id']] ?? $streamName;
            } elseif (!empty($listener['remote_id'])) {
                $listenerUrl = $remoteUrls[$listener['remote_id']] ?? null;
                $streamName = $remoteNames[$listener['remote_id']] ?? $streamName;
            }

            if (null === $listenerUrl) {
                continue;
            }

            $entry = [
                'idsite' => $siteId,
                'rec' => 1,
                'action_name' => 'Listeners / ' . $stationName . ' / ' . $streamName,
                'url' => $listenerUrl,
                'rand' => random_int(10000, 99999),
                'apiv' => 1,
                'ua' => $listener['listener_user_agent'],
                'cid' => substr($listener['listener_hash'], 0, 16),
            ];

            // If this listener is already registered, this is a "ping" update.
            if (null !== $webhookLastSent && $webhookLastSent->gt($listener['timestamp_start'])) {
                $entry['ping'] = 1;
            }

            if (!empty($apiToken)) {
                $entry['cip'] = $listener['listener_ip'];
            }

            $entries[] = $entry;
            $i++;

            if (100 === $i) {
                $this->sendBatch($webhook, $apiUrl, $apiToken, $entries);
                $entries = [];
                $i = 0;
            }
        }

        $this->sendBatch($webhook, $apiUrl, $apiToken, $entries);
    }

    private function sendBatch(
        StationWebhook $webhook,
        UriInterface $apiUrl,
        ?string $apiToken,
        array $entries
    ): void {
        if (empty($entries)) {
            return;
        }

        $jsonBody = [
            'requests' => array_map(static function ($row) {
                return '?' . http_build_query($row);
            }, $entries),
        ];

        if (!empty($apiToken)) {
            $jsonBody['token_auth'] = $apiToken;
        }

        $response = $this->userUrlHttpClient->post($apiUrl, [
            RequestOptions::JSON => $jsonBody,
        ]);

        $this->logHttpResponse(
            $webhook,
            $response,
            $jsonBody
        );
    }
}
