<?php

declare(strict_types=1);

namespace App\Turnstile;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Server-side Cloudflare Turnstile verification. The secret never enters logs.
 */
final class TurnstileVerifier
{
    public const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
    public const TIMEOUT_SECONDS = 5;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly LoggerInterface $logger,
        private readonly TurnstileOutageStore $outages,
    ) {
    }

    /**
     * @param list<string> $allowedHostnames
     */
    public function verify(string $secret, string $token, string $remoteIp, string $action, array $allowedHostnames): TurnstileVerdict
    {
        if ('' === $secret || '' === $token) {
            return TurnstileVerdict::Rejected;
        }

        $payload = $this->post($secret, $token, $remoteIp);
        if (null === $payload) {
            return TurnstileVerdict::Unavailable;
        }

        if (true !== ($payload['success'] ?? false)) {
            return TurnstileVerdict::Rejected;
        }
        if (($payload['action'] ?? null) !== $action) {
            return TurnstileVerdict::Rejected;
        }
        $hostname = $payload['hostname'] ?? null;
        if (!\is_string($hostname) || !\in_array(strtolower($hostname), $allowedHostnames, true)) {
            return TurnstileVerdict::Rejected;
        }

        $this->outages->clear();

        return TurnstileVerdict::Accepted;
    }

    /**
     * A dummy token must come back as invalid-input-response for a valid secret.
     */
    public function secretLooksValid(string $secret): bool
    {
        $payload = $this->post($secret, 'invalid-turnstile-token', '127.0.0.1');
        if (null === $payload) {
            return false;
        }
        $codes = $payload['error-codes'] ?? [];
        if (!\is_array($codes)) {
            return false;
        }

        return \in_array('invalid-input-response', $codes, true)
            && !\in_array('invalid-input-secret', $codes, true);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function post(string $secret, string $token, string $remoteIp): ?array
    {
        try {
            $response = $this->httpClient->request('POST', self::VERIFY_URL, [
                'timeout' => self::TIMEOUT_SECONDS,
                'max_duration' => self::TIMEOUT_SECONDS,
                'body' => [
                    'secret' => $secret,
                    'response' => $token,
                    'remoteip' => $remoteIp,
                ],
            ]);
            $status = $response->getStatusCode();
            if ($status >= 500) {
                $this->markUnavailable('http_'.$status);

                return null;
            }
            $payload = $response->toArray(false);
        } catch (TransportExceptionInterface) {
            $this->markUnavailable('timeout');

            return null;
        } catch (\Throwable) {
            $this->markUnavailable('invalid_response');

            return null;
        }

        return $payload;
    }

    private function markUnavailable(string $reason): void
    {
        $this->outages->mark();
        $this->logger->error('Turnstile siteverify unavailable.', ['reason' => $reason]);
    }
}
