<?php

declare(strict_types=1);

namespace App\Radio\AutoDJ\RemoteUrl;

use App\Exception\RemoteUrlUnavailableException;
use App\Service\GuzzleFactory;
use App\Utilities\UserUrlFilter;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\RequestOptions;
use LogicException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;
use RuntimeException;
use Symfony\Component\Mime\MimeTypes;

final readonly class RemoteUrlResolver
{
    private const int MAX_REDIRECTS = 5;

    private const float REDIRECT_TIMEOUT_SECONDS = 5.0;
    private const float PLAYLIST_TIMEOUT_SECONDS = 3.0;

    private const int MAX_PLAYLIST_BYTES = 10 * 1024 * 1024;
    private const int READ_CHUNK_BYTES = 8 * 1024;

    /**
     * M3U and PLS playlists use audio media types.
     *
     * @see MimeTypes
     * @see https://www.rfc-editor.org/rfc/rfc8216#section-4
     */
    private const array PLAYLIST_MEDIA_TYPES = [
        'audio/mpegurl',
        'audio/x-mpegurl',
        'audio/scpls',
        'audio/x-scpls',
    ];

    private Client $httpClient;

    public function __construct(
        GuzzleFactory $httpFactory,
        private UserUrlFilter $userUrlFilter
    ) {
        $this->httpClient = $httpFactory->buildClient([
            RequestOptions::CONNECT_TIMEOUT => 2.0,
            RequestOptions::TIMEOUT => 3.0,
        ]);
    }

    /**
     * Returns the last URL of the redirect chain without reading the response body
     *
     * @throws RemoteUrlUnavailableException
     */
    public function resolveFinalUrl(string $url): string
    {
        $timeoutAt = microtime(true) + self::REDIRECT_TIMEOUT_SECONDS;

        try {
            $this->filterUrl($url);

            $response = $this->httpClient->get(
                $url,
                $this->getResolveFinalUrlOptions($timeoutAt)
            );
        } catch (RequestException $exception) {
            return $this->getFinalUrlFromAbortedRequest($exception);
        } catch (LogicException | GuzzleException $exception) {
            throw new RemoteUrlUnavailableException(
                message: "The remote URL \"{$url}\" is not reachable: {$exception->getMessage()}",
                previous: $exception
            );
        }

        throw new RemoteUrlUnavailableException(
            "The remote URL \"{$url}\" responded with HTTP {$response->getStatusCode()} and no usable redirect."
        );
    }

    /**
     * @throws RemoteUrlUnavailableException
     */
    public function fetchPlaylistBody(string $finalUrl): string
    {
        $timeoutAt = microtime(true) + self::PLAYLIST_TIMEOUT_SECONDS;

        try {
            $response = $this->httpClient->get($finalUrl, [
                RequestOptions::ALLOW_REDIRECTS => false,
                RequestOptions::STREAM => true,
                RequestOptions::ON_HEADERS => static function (ResponseInterface $response) use ($finalUrl): void {
                    self::assertPlaylistHeaders($finalUrl, $response);
                },
            ]);
        } catch (GuzzleException $exception) {
            // Guzzle wraps exceptions thrown from on_headers in a generic RequestException.
            $headerError = $exception->getPrevious();
            if ($headerError instanceof RemoteUrlUnavailableException) {
                throw $headerError;
            }

            throw new RemoteUrlUnavailableException(
                message: "The remote playlist \"{$finalUrl}\" could not be loaded: {$exception->getMessage()}",
                previous: $exception
            );
        }

        return $this->readPlaylistBody(
            $finalUrl,
            $response->getBody(),
            $timeoutAt
        );
    }

    private function getResolveFinalUrlOptions(float $timeoutAt): array
    {
        return [
            RequestOptions::ALLOW_REDIRECTS => [
                'max' => self::MAX_REDIRECTS,
                'protocols' => ['http', 'https'],
                'referer' => false,
                'on_redirect' => function (
                    RequestInterface $request,
                    ResponseInterface $response,
                    UriInterface $nextUri
                ) use ($timeoutAt): void {
                    $this->checkRedirectHop($nextUri, $timeoutAt);
                },
            ],
            RequestOptions::ON_HEADERS => static function (ResponseInterface $response): void {
                if (!self::isRedirect($response)) {
                    throw new RuntimeException('Stopped reading the remote URL after its response headers.');
                }
            },
            // Needed for Shoutcast v1 so curl doesn't reject those
            'curl' => [
                CURLOPT_HTTP200ALIASES => ['ICY 200 OK'],
            ],
        ];
    }

    private function checkRedirectHop(UriInterface $nextUri, float $timeoutAt): void
    {
        if (microtime(true) > $timeoutAt) {
            throw new RemoteUrlUnavailableException("Following the redirects to \"{$nextUri}\" took too long.");
        }

        $this->filterUrl((string) $nextUri);
    }

    private function filterUrl(string $url): void
    {
        $this->userUrlFilter->filterSensitiveUserUrl($url, 'Remote Playlist');
    }

    private static function isRedirect(ResponseInterface $response): bool
    {
        return $response->getStatusCode() >= 300 && $response->getStatusCode() < 400;
    }

    /**
     * @throws RemoteUrlUnavailableException
     */
    private function getFinalUrlFromAbortedRequest(RequestException $exception): string
    {
        $finalUrl = (string) $exception->getRequest()->getUri();

        if (!$this->isSuccessfulResponse($exception)) {
            throw new RemoteUrlUnavailableException(
                message: "The remote URL \"{$finalUrl}\" is not playable: {$exception->getMessage()}",
                previous: $exception
            );
        }

        return $finalUrl;
    }

    private function isSuccessfulResponse(RequestException $exception): bool
    {
        $response = $exception->getResponse();
        if ($response !== null) {
            return $response->getStatusCode() >= 200 && $response->getStatusCode() < 300;
        }

        // For an "ICY 200 OK" status Guzzle can't build a response
        return ($exception->getHandlerContext()['http_code'] ?? 0) === 200;
    }

    /**
     * @throws RemoteUrlUnavailableException
     */
    private static function assertPlaylistHeaders(string $finalUrl, ResponseInterface $response): void
    {
        $statusCode = $response->getStatusCode();
        if ($statusCode < 200 || $statusCode >= 300) {
            throw new RemoteUrlUnavailableException(
                "The remote playlist \"{$finalUrl}\" responded with HTTP {$statusCode}."
            );
        }

        if (self::isAudioStream($response)) {
            throw new RemoteUrlUnavailableException(
                "The remote playlist URL \"{$finalUrl}\" delivers audio instead of a playlist."
            );
        }

        if ((int) $response->getHeaderLine('Content-Length') > self::MAX_PLAYLIST_BYTES) {
            throw new RemoteUrlUnavailableException("The remote playlist \"{$finalUrl}\" is too large.");
        }
    }

    private static function isAudioStream(ResponseInterface $response): bool
    {
        $mediaType = strtolower(trim(explode(';', $response->getHeaderLine('Content-Type'))[0]));

        return str_starts_with($mediaType, 'audio/')
            && !in_array($mediaType, self::PLAYLIST_MEDIA_TYPES, true);
    }

    /**
     * @throws RemoteUrlUnavailableException
     */
    private function readPlaylistBody(string $finalUrl, StreamInterface $stream, float $timeoutAt): string
    {
        $body = '';

        try {
            while (!$stream->eof()) {
                if (microtime(true) > $timeoutAt) {
                    throw new RemoteUrlUnavailableException(
                        "The remote playlist \"{$finalUrl}\" took too long to load."
                    );
                }

                $body .= $stream->read(self::READ_CHUNK_BYTES);

                if (strlen($body) > self::MAX_PLAYLIST_BYTES) {
                    throw new RemoteUrlUnavailableException("The remote playlist \"{$finalUrl}\" is too large.");
                }
            }
        } catch (RuntimeException $exception) {
            throw new RemoteUrlUnavailableException(
                message: "The remote playlist \"{$finalUrl}\" could not be read: {$exception->getMessage()}",
                previous: $exception
            );
        } finally {
            $stream->close();
        }

        return $body;
    }
}
