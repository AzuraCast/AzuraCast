<?php

declare(strict_types=1);

namespace App\Service\Guzzle;

use App\Utilities\Types;
use App\Utilities\Urls;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\RequestOptions;
use LogicException;
use PhpIP\IP;
use PhpIP\IPv4;
use PhpIP\IPv6;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\UriInterface;
use Throwable;

/**
 * GuzzleHTTP middleware for untrusted user-supplied URLs that checks
 * each "hop" (including redirects), pulls the host IP, prevents it if it's
 * internal, and pins its DNS resolution to the cURL request for improved
 * security.
 */
final class UserUrlMiddleware
{
    public const string MIDDLEWARE_NAME = 'filter_user_urls';

    /**
     * @var callable(RequestInterface, array): PromiseInterface
     */
    private $nextHandler;

    /**
     * @param callable(RequestInterface, array): PromiseInterface $nextHandler Next handler to invoke.
     */
    public function __construct(
        callable $nextHandler,
        private readonly ?string $context = null
    ) {
        $this->nextHandler = $nextHandler;
    }

    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $fn = $this->nextHandler;

        $uri = $request->getUri();

        $host = $uri->getHost();
        $port = $uri->getPort() ?? ($uri->getScheme() === 'https' ? 443 : 80);

        $ips = self::getIpsFromUri(
            uri: $uri,
            context: $this->context,
            forceIp: $options[RequestOptions::FORCE_IP_RESOLVE] ?? null
        );

        self::verifyUriIsNotInternal($uri, $ips, $this->context);

        $formattedIps = array_map(static function (IP $ip): string {
            // libcurl requires IPv6 addresses in CURLOPT_RESOLVE to be enclosed in brackets
            return ($ip instanceof IPv6)
                ? '[' . $ip->humanReadable(false) . ']'
                : $ip->humanReadable(false);
        }, $ips);

        // Syntax: HOST:PORT:ADDRESS[,ADDRESS]
        $resolveRule = sprintf('%s:%d:%s', $host, $port, implode(',', $formattedIps));

        $options['curl'][CURLOPT_RESOLVE] = array_merge(
            $options['curl'][CURLOPT_RESOLVE] ?? [],
            [$resolveRule]
        );

        return $fn($request, $options);
    }

    public static function middleware(?string $context = null): callable
    {
        return static function (callable $handler) use ($context): self {
            return new self($handler, $context);
        };
    }

    /**
     * @param UriInterface $uri
     * @param string|null $context
     * @param string|null $forceIp GuzzleHttp's "force_ip_resolve" value (null, v4 or v6)
     * @return IP[]
     */
    public static function getIpsFromUri(
        UriInterface $uri,
        ?string $context = null,
        ?string $forceIp = null
    ): array {
        $host = $uri->getHost();

        try {
            // If the URI is an IP address already.
            return [
                IP::create($host),
            ];
        } catch (Throwable) {
            $ips = [];

            if ($forceIp !== 'v6') {
                $aRecords = @dns_get_record($host, DNS_A) ?: [];
                foreach ($aRecords as $record) {
                    if (!empty($record['ip'])) {
                        try {
                            $ips[] = IPv4::create($record['ip']);
                        } catch (Throwable) {
                            // Noop
                        }
                    }
                }

                // Fall back to gethostbyname if dns record pulling fails.
                if (empty($ips)) {
                    $hostNames = @gethostbynamel($host) ?: [];
                    foreach ($hostNames as $record) {
                        if (!empty($record)) {
                            try {
                                $ips[] = IPv4::create($record);
                            } catch (Throwable) {
                                // Noop
                            }
                        }
                    }
                }
            }

            if ($forceIp !== 'v4') {
                $aaaaRecords = @dns_get_record($host, DNS_AAAA) ?: [];
                foreach ($aaaaRecords as $record) {
                    if (!empty($record['ipv6'])) {
                        try {
                            $ips[] = IPv6::create($record['ipv6']);
                        } catch (Throwable) {
                            // Noop
                        }
                    }
                }
            }

            if (empty($ips)) {
                throw new LogicException(
                    message: sprintf('Could not fetch %s IP for URL "%s"', $context, $host),
                );
            }

            return $ips;
        }
    }

    /**
     * @param mixed $uri
     * @param IP[]|null $ips
     * @param string|null $context
     * @return void
     */
    public static function verifyUriIsNotInternal(
        mixed $uri,
        ?array $ips = null,
        ?string $context = null,
    ): void {
        if (!($uri instanceof UriInterface)) {
            $uri = Urls::parseUserUrl(
                url: Types::stringOrNull($uri, true),
                context: $context ?? 'User-Supplied URL'
            );
        }

        $ips ??= self::getIpsFromUri($uri, $context);
        $commonMessage = 'Internal URLs are disabled for this installation.';

        foreach ($ips as $ip) {
            if ($ip->isLinkLocal()) {
                throw new LogicException(
                    message: sprintf(
                        'Resolved IP for %s URL "%s" (%s) is link-local. ' . $commonMessage,
                        $context,
                        $uri,
                        $ip
                    )
                );
            }

            if ($ip->isLoopback()) {
                throw new LogicException(
                    message: sprintf(
                        'Resolved IP for %s URL "%s" (%s) is loopback. ' . $commonMessage,
                        $context,
                        $uri,
                        $ip
                    )
                );
            }

            if ($ip->isReserved()) {
                throw new LogicException(
                    message: sprintf(
                        'Resolved IP for %s URL "%s" (%s) is reserved. ' . $commonMessage,
                        $context,
                        $uri,
                        $ip
                    )
                );
            }

            if ($ip->isPrivate()) {
                throw new LogicException(
                    message: sprintf(
                        'Resolved IP for %s URL "%s" (%s) is private. ' . $commonMessage,
                        $context,
                        $uri,
                        $ip
                    )
                );
            }
        }
    }
}
