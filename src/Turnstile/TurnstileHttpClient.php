<?php

declare(strict_types=1);

namespace App\Turnstile;

use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * HTTP client used only for Turnstile siteverify, so tests can replace the transport
 * after the request subscriber has already been constructed.
 */
final class TurnstileHttpClient implements HttpClientInterface
{
    private static ?HttpClientInterface $override = null;

    public function __construct(
        private HttpClientInterface $inner,
    ) {
    }

    public static function override(?HttpClientInterface $client): void
    {
        self::$override = $client;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        return $this->client()->request($method, $url, $options);
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return $this->client()->stream($responses, $timeout);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function withOptions(array $options): static
    {
        $clone = clone $this;
        $clone->inner = $this->inner->withOptions($options);

        return $clone;
    }

    private function client(): HttpClientInterface
    {
        return self::$override ?? $this->inner;
    }
}
