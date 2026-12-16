<?php

declare(strict_types=1);

namespace App\PlatformSettings;

use App\Repository\PlatformSettingsRepository;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Reads platform settings with a short cache.app TTL so every request does not hit the database.
 *
 * Fail-open: any database or cache failure yields the defaults (maintenance off, no banner)
 * and a log entry, so a settings outage can never lock the site.
 */
final class PlatformSettingsProvider
{
    public const CACHE_KEY = 'platform_settings.snapshot.v1';
    public const TTL_SECONDS = 30;

    public function __construct(
        private readonly PlatformSettingsRepository $repository,
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function get(): PlatformSettingsSnapshot
    {
        try {
            /** @var array<string, mixed> $data */
            $data = $this->cache->get(self::CACHE_KEY, function (ItemInterface $item): array {
                $item->expiresAfter(self::TTL_SECONDS);
                $row = $this->repository->fetchRow();

                return (null === $row ? PlatformSettingsSnapshot::defaults() : PlatformSettingsSnapshot::fromRow($row))->toCache();
            });

            return PlatformSettingsSnapshot::fromCache($data);
        } catch (\Throwable $e) {
            $this->logger->error('Platform settings could not be read; treating maintenance as off.', ['exception' => $e]);

            return PlatformSettingsSnapshot::defaults();
        }
    }

    /**
     * Uncached read for the admin screen and save/reset flows.
     */
    public function getFresh(): PlatformSettingsSnapshot
    {
        $row = $this->repository->fetchRow();

        return null === $row ? PlatformSettingsSnapshot::defaults() : PlatformSettingsSnapshot::fromRow($row);
    }

    public function invalidate(): void
    {
        try {
            $this->cache->delete(self::CACHE_KEY);
        } catch (\Throwable $e) {
            $this->logger->error('Platform settings cache could not be cleared.', ['exception' => $e]);
        }
    }
}
