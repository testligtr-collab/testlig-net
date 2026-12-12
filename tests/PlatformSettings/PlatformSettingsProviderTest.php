<?php

declare(strict_types=1);

namespace App\Tests\PlatformSettings;

use App\Enum\PlatformBannerTone;
use App\PlatformSettings\PlatformSettingsProvider;
use App\PlatformSettings\PlatformSettingsSnapshot;
use App\Repository\PlatformSettingsRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Cache\CacheInterface;

final class PlatformSettingsProviderTest extends TestCase
{
    public function testDefaultsMeanMaintenanceOffAndNoBanner(): void
    {
        $defaults = PlatformSettingsSnapshot::defaults();

        self::assertFalse($defaults->maintenanceEnabled);
        self::assertFalse($defaults->hasRecord);
        self::assertSame(0, $defaults->version);
        self::assertFalse($defaults->isBannerActiveAt(new \DateTimeImmutable('2026-06-01 12:00:00', new \DateTimeZone('UTC'))));
        self::assertSame('Testlig kısa bir bakımda. Lütfen birazdan tekrar deneyin.', $defaults->effectiveMaintenanceMessage());
    }

    public function testBannerWindowIsStartInclusiveAndEndExclusive(): void
    {
        $utc = new \DateTimeZone('UTC');
        $clock = new MockClock('2026-06-01 12:00:00', 'UTC');
        $snapshot = new PlatformSettingsSnapshot(
            false,
            '',
            true,
            'Duyuru',
            PlatformBannerTone::Info,
            null,
            new \DateTimeImmutable('2026-06-01 12:00:00', $utc),
            new \DateTimeImmutable('2026-06-01 13:00:00', $utc),
            3,
            new \DateTimeImmutable('2026-05-30 08:00:00', $utc),
            true,
        );

        self::assertFalse($snapshot->isBannerActiveAt($clock->now()->modify('-1 second')));
        self::assertTrue($snapshot->isBannerActiveAt(\DateTimeImmutable::createFromInterface($clock->now())));
        $clock->sleep(3599);
        self::assertTrue($snapshot->isBannerActiveAt(\DateTimeImmutable::createFromInterface($clock->now())));
        $clock->sleep(1);
        self::assertFalse($snapshot->isBannerActiveAt(\DateTimeImmutable::createFromInterface($clock->now())));
    }

    public function testDisabledOrEmptyBannerIsNeverActive(): void
    {
        $now = new \DateTimeImmutable('2026-06-01 12:00:00', new \DateTimeZone('UTC'));
        $disabled = new PlatformSettingsSnapshot(false, '', false, 'Metin', PlatformBannerTone::Info, null, null, null, 1, $now, true);
        $empty = new PlatformSettingsSnapshot(false, '', true, '', PlatformBannerTone::Info, null, null, null, 1, $now, true);

        self::assertFalse($disabled->isBannerActiveAt($now));
        self::assertFalse($empty->isBannerActiveAt($now));
    }

    public function testBannerHashChangesWhenTheSettingsAreSavedAgain(): void
    {
        $at = new \DateTimeImmutable('2026-06-01 12:00:00', new \DateTimeZone('UTC'));
        $one = new PlatformSettingsSnapshot(false, '', true, 'Metin', PlatformBannerTone::Info, null, null, null, 1, $at, true);
        $two = new PlatformSettingsSnapshot(false, '', true, 'Metin', PlatformBannerTone::Info, null, null, null, 2, $at->modify('+1 minute'), true);

        self::assertNotSame($one->bannerHash(), $two->bannerHash());
        self::assertSame($one->bannerHash(), $one->bannerHash());
    }

    public function testCacheRoundTripKeepsEveryField(): void
    {
        $utc = new \DateTimeZone('UTC');
        $page = Uuid::v7()->toRfc4122();
        $snapshot = new PlatformSettingsSnapshot(
            true,
            'Mesaj',
            true,
            'Duyuru',
            PlatformBannerTone::Warning,
            $page,
            new \DateTimeImmutable('2026-06-01 12:00:00', $utc),
            new \DateTimeImmutable('2026-06-02 12:00:00', $utc),
            4,
            new \DateTimeImmutable('2026-05-30 08:00:00', $utc),
            true,
        );

        $copy = PlatformSettingsSnapshot::fromCache($snapshot->toCache());

        self::assertEquals($snapshot, $copy);
    }

    public function testDatabaseFailureFailsOpenWithADefaultSnapshotAndALogEntry(): void
    {
        $repository = $this->createMock(PlatformSettingsRepository::class);
        $repository->method('fetchRow')->willThrowException(new \RuntimeException('database is down'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        $provider = new PlatformSettingsProvider($repository, new TagAwareAdapter(new ArrayAdapter()), $logger);

        $snapshot = $provider->get();
        self::assertFalse($snapshot->maintenanceEnabled);
        self::assertFalse($snapshot->hasRecord);
    }

    public function testCacheFailureFailsOpenToo(): void
    {
        $repository = $this->createMock(PlatformSettingsRepository::class);
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('get')->willThrowException(new \RuntimeException('cache is down'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        $snapshot = (new PlatformSettingsProvider($repository, $cache, $logger))->get();

        self::assertFalse($snapshot->maintenanceEnabled);
    }

    public function testRowIsReadOncePerCacheWindowAndInvalidateForcesAReread(): void
    {
        $row = [
            'id' => Uuid::v7()->toBinary(),
            'maintenance_enabled' => 1,
            'maintenance_message' => 'Bakım',
            'banner_enabled' => 0,
            'banner_text' => '',
            'banner_tone' => 'info',
            'banner_link_page_id' => null,
            'banner_starts_at' => null,
            'banner_ends_at' => null,
            'version' => 2,
            'updated_at' => '2026-06-01 12:00:00',
        ];
        $repository = $this->createMock(PlatformSettingsRepository::class);
        $repository->expects(self::exactly(2))->method('fetchRow')->willReturn($row);
        $logger = $this->createMock(LoggerInterface::class);
        $provider = new PlatformSettingsProvider($repository, new TagAwareAdapter(new ArrayAdapter()), $logger);

        self::assertTrue($provider->get()->maintenanceEnabled);
        self::assertTrue($provider->get()->maintenanceEnabled);
        $provider->invalidate();
        self::assertSame(2, $provider->get()->version);
    }
}
