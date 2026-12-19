<?php

declare(strict_types=1);

namespace App\Tests\Homepage;

use App\Homepage\HomepageSectionCatalog;
use App\Homepage\HomepageSectionDefinition;
use App\Repository\HomepageSectionLayoutRepository;
use App\Service\Homepage\HomepageSectionLayoutResolver;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;

final class HomepageSectionLayoutResolverTest extends TestCase
{
    public function testResolvesCodeDefaultsWithExactOrderWhenUsingDefaultEntries(): void
    {
        $resolver = $this->createResolverWithoutDb();

        $resolved = $resolver->resolveStored(
            HomepageSectionCatalog::defaultEntries(),
            0,
            false,
            null,
        );

        self::assertFalse($resolved->hasCustomLayout);
        self::assertSame(0, $resolved->version);
        self::assertSame([], $resolved->ignoredStoredKeys);
        self::assertSame([], $resolved->completedMissingKeys);
        self::assertCount(12, $resolved->sections);
        self::assertCount(12, $resolved->visibleSections);

        $keys = array_map(static fn ($item): string => $item->key, $resolved->sections);
        self::assertSame(
            ['hero', 'siniflar', 'adimlar', 'seviyeler', 'vitrin', 'icerikler', 'ogretmenler', 'kurumlar', 'neden', 'her-ekran', 'haberler', 'closing'],
            $keys,
        );
    }

    public function testCompletesFutureNewlyAddedSectionUsingCodeDefaultsWithoutLosingCustomOrder(): void
    {
        $resolver = $this->createResolverWithoutDb();

        $extendedCatalog = [
            ...HomepageSectionCatalog::all(),
        ];
        // Insert a new code-registered section right before closing, simulating a future release.
        $closing = array_pop($extendedCatalog);
        self::assertInstanceOf(HomepageSectionDefinition::class, $closing);
        $extendedCatalog[] = new HomepageSectionDefinition(
            key: 'yeni-vitrin-alani',
            domId: 'yeni-vitrin-alani',
            title: 'Yeni eklenen bölüm',
            description: 'Gelecek sürümde koda eklenen yeni bölüm.',
            template: 'homepage/_news.html.twig',
            canReorder: true,
            canHide: true,
            defaultVisible: true,
            lockNote: null,
        );
        $extendedCatalog[] = $closing;

        // Stored DB entries come from an older release (no 'yeni-vitrin-alani' key yet).
        $oldStored = [
            ['key' => 'hero', 'visible' => true],
            ['key' => 'haberler', 'visible' => true],
            ['key' => 'siniflar', 'visible' => false],
            ['key' => 'seviyeler', 'visible' => true],
            ['key' => 'vitrin', 'visible' => true],
            ['key' => 'icerikler', 'visible' => true],
            ['key' => 'ogretmenler', 'visible' => true],
            ['key' => 'kurumlar', 'visible' => true],
            ['key' => 'her-ekran', 'visible' => true],
            ['key' => 'closing', 'visible' => true],
        ];

        $resolved = $resolver->resolveStored($oldStored, 3, true, new \DateTimeImmutable('2026-12-01 10:00:00'), $extendedCatalog);

        self::assertSame(['adimlar', 'neden', 'yeni-vitrin-alani'], $resolved->completedMissingKeys);
        self::assertSame([], $resolved->ignoredStoredKeys);
        $keys = array_map(static fn ($item): string => $item->key, $resolved->sections);
        self::assertSame(
            ['hero', 'haberler', 'siniflar', 'seviyeler', 'vitrin', 'icerikler', 'ogretmenler', 'kurumlar', 'her-ekran', 'adimlar', 'neden', 'yeni-vitrin-alani', 'closing'],
            $keys,
        );

        $visibleKeys = array_map(static fn ($item): string => $item->key, $resolved->visibleSections);
        self::assertNotContains('siniflar', $visibleKeys);
        self::assertContains('yeni-vitrin-alani', $visibleKeys);
    }

    public function testIgnoresRemovedStoredKeysAndEnforcesFixedLocksOnCorruptStoredRows(): void
    {
        $resolver = $this->createResolverWithoutDb();

        $corruptStored = [
            ['key' => 'haberler', 'visible' => false],
            ['key' => 'eski-kaldirilmis-bolum', 'visible' => true],
            ['key' => 'hero', 'visible' => false],
            ['key' => 'icerikler', 'visible' => false],
            ['key' => 'siniflar', 'visible' => true],
            ['key' => 'siniflar', 'visible' => false], // duplicate entry
            ['key' => 'closing', 'visible' => false],
        ];

        $resolved = $resolver->resolveStored($corruptStored, 5, true, new \DateTimeImmutable('2026-12-01 10:00:00'));

        self::assertSame(['eski-kaldirilmis-bolum'], $resolved->ignoredStoredKeys);
        self::assertContains('seviyeler', $resolved->completedMissingKeys);

        $keys = array_map(static fn ($item): string => $item->key, $resolved->sections);
        self::assertSame('hero', $keys[0]);
        self::assertSame('closing', $keys[\count($keys) - 1]);
        self::assertNotContains('eski-kaldirilmis-bolum', $keys);
        self::assertCount(12, $keys);

        $visibleByKey = [];
        foreach ($resolved->sections as $item) {
            $visibleByKey[$item->key] = $item->visible;
        }
        // Mandatory anchor-referenced and fixed sections remain visible even if DB row stored false.
        self::assertTrue($visibleByKey['hero']);
        self::assertTrue($visibleByKey['closing']);
        self::assertTrue($visibleByKey['icerikler']);
        self::assertTrue($visibleByKey['vitrin']);
        self::assertTrue($visibleByKey['ogretmenler']);
        self::assertTrue($visibleByKey['kurumlar']);
        self::assertTrue($visibleByKey['her-ekran']);
        // First stored value wins for duplicate reorderable keys.
        self::assertTrue($visibleByKey['siniflar']);
        self::assertFalse($visibleByKey['haberler']);
    }

    private function createResolverWithoutDb(): HomepageSectionLayoutResolver
    {
        $registry = $this->createMock(ManagerRegistry::class);
        $repository = new HomepageSectionLayoutRepository($registry);

        return new HomepageSectionLayoutResolver($repository);
    }
}
