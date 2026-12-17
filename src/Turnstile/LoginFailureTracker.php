<?php

declare(strict_types=1);

namespace App\Turnstile;

use Psr\Cache\CacheItemPoolInterface;

/**
 * Counts failed logins for 15 minutes by username and by IP.
 * Turnstile is required after three failures on either key.
 */
final class LoginFailureTracker
{
    public const THRESHOLD = 3;
    private const TTL = 900;

    public function __construct(
        private readonly CacheItemPoolInterface $cache,
    ) {
    }

    public function record(string $username, string $ip): void
    {
        $this->increment($this->userKey($username));
        $this->increment($this->ipKey($ip));
    }

    public function requiresChallenge(string $username, string $ip): bool
    {
        return $this->count($this->userKey($username)) >= self::THRESHOLD
            || $this->count($this->ipKey($ip)) >= self::THRESHOLD;
    }

    private function increment(string $key): void
    {
        $item = $this->cache->getItem($key);
        $count = $item->isHit() && \is_int($item->get()) ? $item->get() : 0;
        $item->set($count + 1);
        $item->expiresAfter(self::TTL);
        $this->cache->save($item);
    }

    private function count(string $key): int
    {
        $item = $this->cache->getItem($key);
        $value = $item->get();

        return $item->isHit() && \is_int($value) ? $value : 0;
    }

    private function userKey(string $username): string
    {
        return 'turnstile.login.user.'.hash('sha256', mb_strtolower(trim($username), 'UTF-8'));
    }

    private function ipKey(string $ip): string
    {
        return 'turnstile.login.ip.'.hash('sha256', $ip);
    }
}
