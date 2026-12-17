<?php

declare(strict_types=1);

namespace App\Turnstile;

use Psr\Cache\CacheItemPoolInterface;

/**
 * Remembers a recent siteverify outage for the admin system status page.
 */
final class TurnstileOutageStore
{
    public const CACHE_KEY = 'turnstile.siteverify.unavailable';

    public function __construct(
        private readonly CacheItemPoolInterface $cache,
    ) {
    }

    public function mark(): void
    {
        $item = $this->cache->getItem(self::CACHE_KEY);
        $item->set(true);
        $item->expiresAfter(900);
        $this->cache->save($item);
    }

    public function clear(): void
    {
        $this->cache->deleteItem(self::CACHE_KEY);
    }

    public function isUnavailable(): bool
    {
        return true === $this->cache->getItem(self::CACHE_KEY)->get();
    }
}
