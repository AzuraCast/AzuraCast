<?php

declare(strict_types=1);

namespace App\Service;

use App\Service\Guzzle\UserUrlMiddleware;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;

final readonly class GuzzleFactory
{
    public function __construct(
        private array $defaultConfig = []
    ) {
    }

    /**
     * Build a client with the supplied custom configuration merged into the default.
     *
     * @param array|callable(array $config): array $config
     * @return Client
     */
    public function buildClient(
        array|callable $config = []
    ): Client {
        if (is_array($config)) {
            $clientConfig = array_merge($this->defaultConfig, $config);
        } else {
            $clientConfig = $config($this->defaultConfig);
        }

        return new Client($clientConfig);
    }

    /**
     * Build a client that includes the user URL filtering middleware.
     *
     * @param array|callable(array $config): array $config
     * @param string|null $context
     * @return Client
     */
    public function buildUserUrlClient(
        array|callable $config = [],
        ?string $context = null
    ): Client {
        return $this->buildClient(function (array $defaultConfig) use ($config, $context): array {
            if (is_array($config)) {
                $config = array_merge($defaultConfig, $config);
            } else {
                $config = $config($defaultConfig);
            }

            $handler = $config['handler'] ?? null;
            if ($handler instanceof HandlerStack) {
                $handler = clone $handler;
            } else {
                $handler = HandlerStack::create();
            }

            $handler->after(
                'allow_redirects',
                UserUrlMiddleware::middleware($context),
                UserUrlMiddleware::MIDDLEWARE_NAME
            );

            $config['handler'] = $handler;

            return $config;
        });
    }
}
