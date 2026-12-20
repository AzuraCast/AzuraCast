<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Http\ServerRequest;
use App\Utilities\Types;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Apply the "X-Forwarded-*" headers if they exist.
 */
final class ApplyXForwarded extends AbstractMiddleware
{
    public function __invoke(ServerRequest $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $uri = $request->getUri();

        $hasXForwardedHeader = false;
        $xfHostPort = null;

        if ($request->hasHeader('X-Forwarded-For')) {
            $hasXForwardedHeader = true;
        }

        if ($request->hasHeader('X-Forwarded-Proto')) {
            $hasXForwardedHeader = true;
            $xfProto = $this->getFirstHeaderValue($request, 'X-Forwarded-Proto');
            if ($xfProto !== null) {
                $uri = $uri->withScheme($xfProto);
            }
        }

        if ($request->hasHeader('X-Forwarded-Host')) {
            $hasXForwardedHeader = true;

            $xfHost = $this->getFirstHeaderValue($request, 'X-Forwarded-Host');
            $xfHostParts = ($xfHost !== null) ? parse_url('//' . $xfHost) : false;

            if (is_array($xfHostParts) && isset($xfHostParts['host'])) {
                try {
                    $uri = $uri->withHost($xfHostParts['host']);
                    $xfHostPort = $xfHostParts['port'] ?? null;
                } catch (InvalidArgumentException) {
                    // Ignore malformed hosts and keep the one from the original request.
                }
            }
        }

        $xfPort = Types::intOrNull($this->getFirstHeaderValue($request, 'X-Forwarded-Port')) ?? $xfHostPort;

        if ($xfPort !== null) {
            $uri = $uri->withPort($xfPort);
        } elseif ($hasXForwardedHeader) {
            // A vast majority of reverse proxies will be proxying to the default web ports, so
            // if *any* X-Forwarded-* value is set, unset the port in the request.
            $uri = $uri->withPort(null);
        }

        $request = $request->withUri($uri);

        return $handler->handle($request);
    }

    /**
     * Chained proxies can send a comma-separated list.
     * The first entry is the one the client used.
     */
    private function getFirstHeaderValue(ServerRequest $request, string $header): ?string
    {
        return Types::stringOrNull(
            explode(',', $request->getHeaderLine($header))[0],
            true
        );
    }
}
