<?php

declare(strict_types=1);

namespace Unit;

use App\Http\ServerRequest;
use App\Middleware\ApplyXForwarded;
use Codeception\Attribute\DataProvider;
use Codeception\Test\Unit;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest as PsrServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UriInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class ApplyXForwardedTest extends Unit
{
    /**
     * @return array<string, array{array<string, string|list<string>>, string, string, ?int}>
     */
    public static function forwardedHeadersProvider(): array
    {
        return [
            'host only' => [
                ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'radio.example.com'],
                'https',
                'radio.example.com',
                null,
            ],
            'host and separate port' => [
                [
                    'X-Forwarded-Proto' => 'https',
                    'X-Forwarded-Host' => 'radio.example.com',
                    'X-Forwarded-Port' => '4443',
                ],
                'https',
                'radio.example.com',
                4443,
            ],
            'host with port and no separate port' => [
                ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'radio.example.com:4443'],
                'https',
                'radio.example.com',
                4443,
            ],
            'host with port and matching separate port (Traefik)' => [
                [
                    'X-Forwarded-Proto' => 'https',
                    'X-Forwarded-Host' => 'radio.example.com:4443',
                    'X-Forwarded-Port' => '4443',
                ],
                'https',
                'radio.example.com',
                4443,
            ],
            'separate port takes priority over port in host' => [
                [
                    'X-Forwarded-Proto' => 'https',
                    'X-Forwarded-Host' => 'radio.example.com:4443',
                    'X-Forwarded-Port' => '8443',
                ],
                'https',
                'radio.example.com',
                8443,
            ],
            'host with default port' => [
                ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'radio.example.com:443'],
                'https',
                'radio.example.com',
                null,
            ],
            'ipv6 host' => [
                ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => '[2001:db8::1]'],
                'https',
                '[2001:db8::1]',
                null,
            ],
            'ipv6 host with port' => [
                ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => '[2001:db8::1]:8443'],
                'https',
                '[2001:db8::1]',
                8443,
            ],
            'comma-separated hosts from chained proxies' => [
                ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'radio.example.com, proxy.internal'],
                'https',
                'radio.example.com',
                null,
            ],
            'comma-separated hosts with port on the first entry' => [
                [
                    'X-Forwarded-Proto' => 'https',
                    'X-Forwarded-Host' => 'radio.example.com:4443, proxy.internal:8080',
                ],
                'https',
                'radio.example.com',
                4443,
            ],
            'comma-separated ports from chained proxies' => [
                [
                    'X-Forwarded-Proto' => 'https',
                    'X-Forwarded-Host' => 'radio.example.com',
                    'X-Forwarded-Port' => '4443, 8080',
                ],
                'https',
                'radio.example.com',
                4443,
            ],
            'comma-separated protocols from chained proxies' => [
                ['X-Forwarded-Proto' => 'https, http', 'X-Forwarded-Host' => 'radio.example.com'],
                'https',
                'radio.example.com',
                null,
            ],
            'three proxies: hosts with ports' => [
                [
                    'X-Forwarded-Proto' => 'https',
                    'X-Forwarded-Host' => 'radio.example.com:4443, edge.internal:8080, lb.internal:8081',
                ],
                'https',
                'radio.example.com',
                4443,
            ],
            'three proxies: ports' => [
                [
                    'X-Forwarded-Proto' => 'https',
                    'X-Forwarded-Host' => 'radio.example.com',
                    'X-Forwarded-Port' => '4443, 8080, 80',
                ],
                'https',
                'radio.example.com',
                4443,
            ],
            'three proxies: protocols' => [
                ['X-Forwarded-Proto' => 'https, http, http', 'X-Forwarded-Host' => 'radio.example.com'],
                'https',
                'radio.example.com',
                null,
            ],
            'three proxies: all headers' => [
                [
                    'X-Forwarded-For' => '203.0.113.7, 10.0.0.2, 10.0.0.3',
                    'X-Forwarded-Proto' => 'https, http, http',
                    'X-Forwarded-Host' => 'radio.example.com:4443, edge.internal:8080, lb.internal',
                    'X-Forwarded-Port' => '4443, 8080, 80',
                ],
                'https',
                'radio.example.com',
                4443,
            ],
            'three proxies: separate port takes priority over port in host' => [
                [
                    'X-Forwarded-Proto' => 'https, http, http',
                    'X-Forwarded-Host' => 'radio.example.com:4443, edge.internal:8080, lb.internal:80',
                    'X-Forwarded-Port' => '8443, 8080, 80',
                ],
                'https',
                'radio.example.com',
                8443,
            ],
            'three proxies: default port on the first host' => [
                [
                    'X-Forwarded-Proto' => 'https, http, http',
                    'X-Forwarded-Host' => 'radio.example.com:443, edge.internal:8080, lb.internal:8081',
                ],
                'https',
                'radio.example.com',
                null,
            ],
            'three proxies: ipv6 first host with port' => [
                [
                    'X-Forwarded-Proto' => 'https',
                    'X-Forwarded-Host' => '[2001:db8::1]:8443, [2001:db8::2]:8080, lb.internal',
                ],
                'https',
                '[2001:db8::1]',
                8443,
            ],
            'three proxies: malformed later hosts are ignored' => [
                [
                    'X-Forwarded-Proto' => 'https',
                    'X-Forwarded-Host' => 'radio.example.com:4443, bad host, edge.internal:abc',
                ],
                'https',
                'radio.example.com',
                4443,
            ],
            'three proxies: malformed first host keeps the original host' => [
                [
                    'X-Forwarded-Proto' => 'https',
                    'X-Forwarded-Host' => 'bad host, edge.internal:8080, lb.internal:8081',
                ],
                'https',
                'localhost',
                null,
            ],
            'three proxies: empty first host keeps the original host' => [
                [
                    'X-Forwarded-Proto' => 'https',
                    'X-Forwarded-Host' => ', edge.internal:8080, lb.internal:8081',
                ],
                'https',
                'localhost',
                null,
            ],
            'three proxies: forwarded-for only unsets the port' => [
                ['X-Forwarded-For' => '203.0.113.7, 10.0.0.2, 10.0.0.3'],
                'http',
                'localhost',
                null,
            ],
            'four proxies: hosts without spaces after commas' => [
                [
                    'X-Forwarded-Proto' => 'https,http,http,http',
                    'X-Forwarded-Host' => 'radio.example.com:4443,cdn.example.net,edge.internal:8080,lb.internal',
                ],
                'https',
                'radio.example.com',
                4443,
            ],
            'four proxies: separate header lines with port in host' => [
                [
                    'X-Forwarded-Proto' => ['https', 'http', 'http', 'http'],
                    'X-Forwarded-Host' => [
                        'radio.example.com:4443',
                        'cdn.example.net',
                        'edge.internal:8080',
                        'lb.internal',
                    ],
                ],
                'https',
                'radio.example.com',
                4443,
            ],
            'four proxies: separate header lines with separate ports' => [
                [
                    'X-Forwarded-For' => ['203.0.113.7', '198.51.100.4', '10.0.0.2', '10.0.0.3'],
                    'X-Forwarded-Proto' => ['https', 'http', 'http', 'http'],
                    'X-Forwarded-Host' => ['radio.example.com', 'cdn.example.net', 'edge.internal', 'lb.internal'],
                    'X-Forwarded-Port' => ['4443', '443', '8080', '80'],
                ],
                'https',
                'radio.example.com',
                4443,
            ],
            'malformed host keeps the original host' => [
                ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'bad host'],
                'https',
                'localhost',
                null,
            ],
            'empty host keeps the original host' => [
                ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => ''],
                'https',
                'localhost',
                null,
            ],
        ];
    }

    /**
     * @param array<string, string|list<string>> $headers
     */
    #[DataProvider('forwardedHeadersProvider')]
    public function testAppliesForwardedHeadersToUri(
        array $headers,
        string $expectedScheme,
        string $expectedHost,
        ?int $expectedPort
    ): void {
        $uri = $this->runMiddleware($headers);

        self::assertSame($expectedScheme, $uri->getScheme());
        self::assertSame($expectedHost, $uri->getHost());
        self::assertSame($expectedPort, $uri->getPort());
    }

    public function testLeavesUriUntouchedWithoutForwardedHeaders(): void
    {
        $uri = $this->runMiddleware([]);

        self::assertSame('http://localhost:8080/public/test_station', (string)$uri);
    }

    /**
     * @param array<string, string|list<string>> $headers
     */
    private function runMiddleware(array $headers): UriInterface
    {
        $request = new ServerRequest(
            new PsrServerRequest('GET', 'http://localhost:8080/public/test_station', $headers)
        );

        $handler = new class implements RequestHandlerInterface {
            public ?ServerRequestInterface $request = null;

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->request = $request;
                return new Response();
            }
        };

        (new ApplyXForwarded())->process($request, $handler);

        self::assertNotNull($handler->request);
        return $handler->request->getUri();
    }
}
