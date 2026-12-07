<?php

declare(strict_types=1);

namespace App\Tests\Navigation;

use App\Entity\SitePage;
use App\Enum\SitePageStatus;
use App\Navigation\MenuFooterCatalog;
use App\Navigation\MenuFooterItemDefinition;
use App\Repository\MenuFooterLayoutRepository;
use App\Repository\SitePageRepository;
use App\Service\Navigation\MenuFooterLayoutResolver;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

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

    public function testPageEntriesRenderAtStoredPositionWhilePublished(): void
    {
        $pageId = new UuidV7();
        $pageKey = MenuFooterCatalog::pageKey($pageId);
        $resolver = $this->createResolverWithPages([
            $pageId->toRfc4122() => $this->pageStub($pageId, 'Rehber Sayfası', 'rehber-sayfasi', SitePageStatus::Published),
        ]);

        $stored = MenuFooterCatalog::defaultEntries();
        array_splice($stored[MenuFooterCatalog::GROUP_HEADER], 1, 0, [['key' => $pageKey, 'visible' => true]]);
        $stored[MenuFooterCatalog::GROUP_FOOTER_EXPLORE][] = ['key' => $pageKey, 'visible' => true];

        $resolved = $resolver->resolveStored($stored, 4, true, null);
        self::assertFalse($resolved->matchesDefaults);

        $nav = $resolved->headerNavItems('app_public_page_show', 'rehber-sayfasi');
        self::assertSame(['Ana Sayfa', 'Rehber Sayfası', 'Sınıflar', 'Haberler'], array_column($nav, 'label'));
        self::assertSame('/sayfalar/rehber-sayfasi', $nav[1]['url']);
        self::assertTrue($nav[1]['current']);

        $homeCols = $resolved->footerColumnsForShell(MenuFooterCatalog::SHELL_HOMEPAGE);
        self::assertSame(
            ['Sınıflar', 'İçerik dünyası', 'Haberler', 'Blog', 'Rehber Sayfası'],
            array_column($homeCols['explore'], 'label'),
        );
        self::assertSame('/sayfalar/rehber-sayfasi', $homeCols['explore'][4]['url']);
    }

    public function testUnpublishedPageEntryStaysStoredButLeavesVisitorShells(): void
    {
        $pageId = new UuidV7();
        $pageKey = MenuFooterCatalog::pageKey($pageId);
        $resolver = $this->createResolverWithPages([
            $pageId->toRfc4122() => $this->pageStub($pageId, 'Kaldırılmış Sayfa', 'kaldirilmis-sayfa', SitePageStatus::Unpublished),
        ]);

        $stored = MenuFooterCatalog::defaultEntries();
        array_splice($stored[MenuFooterCatalog::GROUP_HEADER], 1, 0, [['key' => $pageKey, 'visible' => true]]);

        $resolved = $resolver->resolveStored($stored, 5, true, null);
        self::assertSame(['Ana Sayfa', 'Sınıflar', 'Haberler'], array_column($resolved->headerNavItems(null), 'label'));

        $headerItems = $resolved->group(MenuFooterCatalog::GROUP_HEADER)->items;
        self::assertSame($pageKey, $headerItems[1]->itemKey());
        self::assertTrue($headerItems[1]->configuredVisible);
        self::assertFalse($headerItems[1]->effectiveVisible);
        self::assertFalse($headerItems[1]->pagePublished);
        self::assertFalse($headerItems[1]->pageMissing);
        self::assertSame('Kaldırılmış Sayfa', $headerItems[1]->pageTitle);
    }

    public function testMissingPageAndLockedGroupEntriesNeverReachVisitorShells(): void
    {
        $missingId = new UuidV7();
        $missingKey = MenuFooterCatalog::pageKey($missingId);
        $resolver = $this->createResolverWithPages([]);

        $stored = MenuFooterCatalog::defaultEntries();
        $stored[MenuFooterCatalog::GROUP_HEADER][] = ['key' => $missingKey, 'visible' => true];
        $stored[MenuFooterCatalog::GROUP_HEADER][] = ['key' => $missingKey, 'visible' => true];
        $stored[MenuFooterCatalog::GROUP_FOOTER_LEGAL][] = ['key' => $missingKey, 'visible' => true];

        $resolved = $resolver->resolveStored($stored, 6, true, null);
        self::assertSame(['Ana Sayfa', 'Sınıflar', 'Haberler'], array_column($resolved->headerNavItems(null), 'label'));
        self::assertContains($missingKey, $resolved->ignoredStoredKeys);

        $headerItems = $resolved->group(MenuFooterCatalog::GROUP_HEADER)->items;
        $last = $headerItems[\count($headerItems) - 1];
        self::assertSame($missingKey, $last->itemKey());
        self::assertTrue($last->pageMissing);
        self::assertFalse($last->effectiveVisible);

        $legalItems = $resolved->group(MenuFooterCatalog::GROUP_FOOTER_LEGAL)->items;
        foreach ($legalItems as $item) {
            self::assertFalse($item->isPageItem());
        }
    }

    /**
     * @param array<string, SitePage> $pagesById
     */
    private function createResolverWithPages(array $pagesById): MenuFooterLayoutResolver
    {
        $pages = $this->createMock(SitePageRepository::class);
        $pages->method('findByIds')->willReturn($pagesById);
        $registry = $this->createMock(ManagerRegistry::class);

        return new MenuFooterLayoutResolver(new MenuFooterLayoutRepository($registry), null, $pages);
    }

    private function pageStub(
        Uuid $id,
        string $title,
        string $slug,
        SitePageStatus $status,
    ): SitePage {
        $page = $this->createMock(SitePage::class);
        $page->method('getId')->willReturn($id);
        $page->method('getTitle')->willReturn($title);
        $page->method('getSlug')->willReturn($slug);
        $page->method('getStatus')->willReturn($status);

        return $page;
    }

    private function createResolverWithoutDb(): MenuFooterLayoutResolver
    {
        $registry = $this->createMock(ManagerRegistry::class);
        $repository = new MenuFooterLayoutRepository($registry);

        return new MenuFooterLayoutResolver($repository);
    }
}
