<?php

declare(strict_types=1);

namespace App\Tests\Navigation;

use App\Navigation\MenuFooterCatalog;
use App\Navigation\MenuFooterItemDefinition;
use App\Repository\MenuFooterLayoutRepository;
use App\Service\Navigation\MenuFooterLayoutResolver;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;

final class MenuFooterLayoutResolverTest extends TestCase
{
    public function testResolvesCodeDefaultsAndPreservesShellDifferencesWhenUncustomized(): void
    {
        $resolver = $this->createResolverWithoutDb();

        $resolved = $resolver->resolveStored(
            MenuFooterCatalog::defaultEntries(),
            0,
            false,
            null,
        );

        self::assertFalse($resolved->hasSavedRecord);
        self::assertTrue($resolved->matchesDefaults);
        self::assertSame(0, $resolved->version);
        self::assertSame([], $resolved->ignoredStoredKeys);
        self::assertSame([], $resolved->completedMissingKeys);
        self::assertSame([], $resolved->suppressedAnchorKeys);

        self::assertSame(
            ['Ana Sayfa', 'Sınıflar', 'Haberler'],
            array_column($resolved->headerNavItems('app_home'), 'label'),
        );
        self::assertSame([true, false, false], array_column($resolved->headerNavItems('app_home'), 'current'));

        $homeCols = $resolved->footerColumnsForShell(MenuFooterCatalog::SHELL_HOMEPAGE);
        self::assertSame(['Ana Sayfa', 'Ücretsiz Başla', 'Giriş Yap'], array_column($homeCols['testlig'], 'label'));
        self::assertSame(['Sınıflar', 'İçerik dünyası', 'Haberler', 'Blog'], array_column($homeCols['explore'], 'label'));
        self::assertSame(['Öğretmenler', 'Kurumlar', 'Her ekranda'], array_column($homeCols['guidance'], 'label'));

        $publicCols = $resolved->footerColumnsForShell(MenuFooterCatalog::SHELL_PUBLIC);
        self::assertSame(['Ana Sayfa', 'Sınıflar', 'Haberler', 'Blog'], array_column($publicCols['platform'], 'label'));
        self::assertSame(['Okullar için', 'Öğretmenler ve veliler'], array_column($publicCols['institutions'], 'label'));
        self::assertSame(['Giriş Yap', 'Kayıt Ol'], array_column($publicCols['support'], 'label'));

        $catalogCols = $resolved->footerColumnsForShell(MenuFooterCatalog::SHELL_CATALOG);
        self::assertSame(
            ['Ana Sayfa', 'Dersleri keşfet', 'Haberler', 'Blog', 'Giriş yap', 'Ücretsiz hesap oluştur'],
            array_column($catalogCols['explore'], 'label'),
        );
    }

    public function testCompletesNewlyAddedCatalogItemAtCodeDefaultWhileKeepingCustomOrder(): void
    {
        $resolver = $this->createResolverWithoutDb();

        $extendedGroups = MenuFooterCatalog::groups();
        $extendedItems = MenuFooterCatalog::items();
        $extendedItems[] = new MenuFooterItemDefinition(
            key: 'header_campaigns',
            groupKey: MenuFooterCatalog::GROUP_HEADER,
            label: 'Duyurular',
            route: 'app_news_index',
            fragment: null,
            targetDisplay: '/haberler',
            activePrefix: null,
            publicNavId: 'campaigns',
            targetHomepageSectionKey: null,
            canReorder: true,
            canHide: true,
            defaultVisible: true,
            lockNote: null,
            shells: [MenuFooterCatalog::SHELL_HOMEPAGE, MenuFooterCatalog::SHELL_PUBLIC, MenuFooterCatalog::SHELL_CATALOG],
        );

        $oldStored = MenuFooterCatalog::defaultEntries();
        $oldStored[MenuFooterCatalog::GROUP_HEADER] = [
            ['key' => 'header_home', 'visible' => true],
            ['key' => 'header_news', 'visible' => true],
            ['key' => 'header_catalog', 'visible' => true],
        ];

        $resolved = $resolver->resolveStored(
            $oldStored,
            3,
            true,
            new \DateTimeImmutable('2026-12-01 12:00:00'),
            null,
            $extendedGroups,
            $extendedItems,
        );

        self::assertSame(['header_campaigns'], $resolved->completedMissingKeys);
        self::assertSame(
            ['Ana Sayfa', 'Haberler', 'Sınıflar', 'Duyurular'],
            array_column($resolved->headerNavItems(null), 'label'),
        );
    }

    public function testIgnoresCorruptUnknownMisplacedAndDuplicateEntriesWithoutBreakingPublicNav(): void
    {
        $resolver = $this->createResolverWithoutDb();

        $corrupt = [
            'unknown_group' => [['key' => 'x', 'visible' => false]],
            MenuFooterCatalog::GROUP_HEADER => [
                'malformed-scalar',
                ['key' => 'header_news', 'visible' => true],
                ['key' => 'footer_blog', 'visible' => true], // misplaced from footer_explore
                ['key' => 'eski_kaldirilmis_link', 'visible' => true],
                ['key' => 'header_home', 'visible' => false], // locked item cannot be hidden or moved
                ['key' => 'header_catalog', 'visible' => false],
                ['key' => 'header_catalog', 'visible' => true], // duplicate
            ],
            MenuFooterCatalog::GROUP_FOOTER_LEGAL => [
                ['key' => 'footer_legal_privacy', 'visible' => false],
            ],
            MenuFooterCatalog::GROUP_FOOTER_GUIDANCE => 'not-an-array',
        ];

        $resolved = $resolver->resolveStored($corrupt, 7, true, new \DateTimeImmutable('2026-12-01 12:00:00'));

        self::assertContains('unknown_group', $resolved->ignoredStoredKeys);
        self::assertContains('footer_blog', $resolved->ignoredStoredKeys);
        self::assertContains('eski_kaldirilmis_link', $resolved->ignoredStoredKeys);
        self::assertContains(MenuFooterCatalog::GROUP_FOOTER_GUIDANCE, $resolved->ignoredStoredKeys);

        $headerNav = $resolved->headerNavItems('app_news_index');
        self::assertSame(['Ana Sayfa', 'Haberler'], array_column($headerNav, 'label'));
        self::assertSame([false, true], array_column($headerNav, 'current'));

        // Mandatory links remain strictly visible despite corrupt stored flags.
        $legalItems = $resolved->group(MenuFooterCatalog::GROUP_FOOTER_LEGAL)->items;
        foreach ($legalItems as $item) {
            self::assertTrue($item->effectiveVisible);
        }
    }

    public function testSuppressesFooterAnchorTargetingHiddenHomepageSectionFrom250(): void
    {
        $resolver = $this->createResolverWithoutDb();

        // Simulate #250 hiding 'vitrin' and 'kurumlar' on the homepage.
        $resolved = $resolver->resolveStored(
            MenuFooterCatalog::defaultEntries(),
            1,
            true,
            new \DateTimeImmutable('2026-12-01 12:00:00'),
            ['hero', 'siniflar', 'seviyeler', 'icerikler', 'ogretmenler', 'her-ekran', 'haberler', 'closing'],
        );

        self::assertSame(['footer_showcase', 'footer_institutions'], $resolved->suppressedAnchorKeys);

        $homeCols = $resolved->footerColumnsForShell(MenuFooterCatalog::SHELL_HOMEPAGE);
        self::assertSame(['footer_catalog', 'footer_news', 'footer_blog'], array_column($homeCols['explore'], 'key'));
        self::assertSame(['footer_teachers', 'footer_everywhere'], array_column($homeCols['guidance'], 'key'));

        $publicCols = $resolved->footerColumnsForShell(MenuFooterCatalog::SHELL_PUBLIC);
        self::assertSame(['footer_teachers'], array_column($publicCols['institutions'], 'key'));
    }

    public function testReorderingGuidanceGroupOverridesDefaultPublicShellInstitutionOrder(): void
    {
        $resolver = $this->createResolverWithoutDb();

        $stored = MenuFooterCatalog::defaultEntries();
        $stored[MenuFooterCatalog::GROUP_FOOTER_GUIDANCE] = [
            ['key' => 'footer_institutions', 'visible' => true],
            ['key' => 'footer_teachers', 'visible' => true],
            ['key' => 'footer_everywhere', 'visible' => true],
        ];

        $resolved = $resolver->resolveStored($stored, 2, true, new \DateTimeImmutable('2026-12-01 12:00:00'));

        $homeCols = $resolved->footerColumnsForShell(MenuFooterCatalog::SHELL_HOMEPAGE);
        self::assertSame(['Kurumlar', 'Öğretmenler', 'Her ekranda'], array_column($homeCols['guidance'], 'label'));

        $publicCols = $resolved->footerColumnsForShell(MenuFooterCatalog::SHELL_PUBLIC);
        self::assertSame(['Okullar için', 'Öğretmenler ve veliler'], array_column($publicCols['institutions'], 'label'));

        // Now reverse guidance to put teachers first (still non-default because institutions is last):
        $stored[MenuFooterCatalog::GROUP_FOOTER_GUIDANCE] = [
            ['key' => 'footer_teachers', 'visible' => true],
            ['key' => 'footer_everywhere', 'visible' => true],
            ['key' => 'footer_institutions', 'visible' => true],
        ];
        $resolvedCustom = $resolver->resolveStored($stored, 3, true, new \DateTimeImmutable('2026-12-01 12:00:00'));
        $publicCustomCols = $resolvedCustom->footerColumnsForShell(MenuFooterCatalog::SHELL_PUBLIC);
        self::assertSame(['Öğretmenler ve veliler', 'Okullar için'], array_column($publicCustomCols['institutions'], 'label'));
    }

    private function createResolverWithoutDb(): MenuFooterLayoutResolver
    {
        $registry = $this->createMock(ManagerRegistry::class);
        $repository = new MenuFooterLayoutRepository($registry);

        return new MenuFooterLayoutResolver($repository);
    }
}
