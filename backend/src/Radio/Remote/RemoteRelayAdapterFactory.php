<?php

declare(strict_types=1);

namespace App\Radio\Remote;

use App\Service\GuzzleFactory;
use App\Utilities\UserUrlFilter;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\RequestOptions;
use NowPlaying\AdapterFactory;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use Psr\Log\LoggerInterface;

/**
 * Its adapters only follow redirects to URLs that pass the user URL filter.
 */
final class RemoteRelayAdapterFactory extends AdapterFactory
{
    public function __construct(
        GuzzleFactory $guzzleFactory,
        UserUrlFilter $userUrlFilter,
        LoggerInterface $logger
    ) {
        $httpFactory = new HttpFactory();

        parent::__construct(
            $httpFactory,
            $httpFactory,
            self::buildHttpClient($guzzleFactory, $userUrlFilter),
            $logger
        );
    }

    private static function buildHttpClient(GuzzleFactory $guzzleFactory, UserUrlFilter $userUrlFilter): Client
    {
        return $guzzleFactory->buildClient([
            RequestOptions::ALLOW_REDIRECTS => [
                'on_redirect' => static function (
                    RequestInterface $request,
                    ResponseInterface $response,
                    UriInterface $nextUri
                ) use ($userUrlFilter): void {
                    $userUrlFilter->filterSensitiveUserUrl((string) $nextUri, 'Remote Relay URL');
                },
            ],
        ]);
    }
}
