<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Entity\MenuFooterLayout;
use App\Entity\User;
use App\Enum\SecurityAuditAction;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Exception\MenuFooterLayoutException;
use App\Navigation\MenuFooterCatalog;
use App\Repository\HomepageSectionLayoutRepository;
use App\Repository\MenuFooterLayoutRepository;
use App\Repository\SecurityAuditEventRepository;
use App\Repository\UserRepository;
use App\Service\Navigation\MenuFooterLayoutManager;
use App\Service\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class AdminMenuFooterFlowTest extends WebTestCase
{
    private const DEFAULT_NAV_HREFS = ['/', '/dersler', '/haberler'];
    private const DEFAULT_NAV_LABELS = ['Ana Sayfa', 'Sınıflar', 'Haberler'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanup();
    }

    protected function tearDown(): void
    {
        $this->cleanup();
        parent::tearDown();
    }

    public function testEndToEndMenuAndFooterFlowSecurityValidationConflictAndRestore(): void
    {
        $saOne = $this->createUser('menu_footer_sa1@example.com', UserRole::SuperAdmin);
        $saTwo = $this->createUser('menu_footer_sa2@example.com', UserRole::SuperAdmin);
        $admin = $this->createUser('menu_footer_admin@example.com', UserRole::Admin);
        $moderator = $this->createUser('menu_footer_mod@example.com', UserRole::Moderator);
        $teacher = $this->createUser('menu_footer_teacher@example.com', UserRole::Teacher);
        $student = $this->createUser('menu_footer_student@example.com', UserRole::Student);
        $unverifiedSa = $this->createUser('menu_footer_unverified_sa@example.com', UserRole::SuperAdmin, verified: false);

        // Step 1: Without DB layout row, all public shells preserve existing menu/footer contracts and 0 DB rows exist.
        $anon = $this->browser();
        foreach ([
            '/' => '/',
            '/dersler' => '/dersler',
            '/haberler' => '/haberler',
            '/blog' => null,
            '/soru-cevap' => null,
            '/giris' => null,
            '/gizlilik' => null,
        ] as $path => $expectedCurrent) {
            $crawler = $anon->request('GET', $path);
            self::assertResponseIsSuccessful($path);
            foreach (['nav[aria-label="Ana menü"]', 'nav[aria-label="Mobil ana menü"]'] as $navSel) {
                self::assertSame(self::DEFAULT_NAV_LABELS, $this->texts($crawler, $navSel.' a'), $path);
                self::assertSame(self::DEFAULT_NAV_HREFS, $this->attrs($crawler, $navSel.' a'), $path);
                $current = $this->attrs($crawler, $navSel.' a[aria-current="page"]');
                self::assertSame(null === $expectedCurrent ? [] : [$expectedCurrent], $current, $path);
            }
            self::assertGreaterThan(0, $crawler->filter('footer a[href="/blog"]')->count(), $path);
            self::assertGreaterThan(0, $crawler->filter('footer a[href="/haberler"]')->count(), $path);
            self::assertGreaterThan(0, $crawler->filter('footer a[href="/gizlilik"]')->count(), $path);
        }

        // Verify shell-specific default labels are preserved untouched when no config row exists.
        $homeCrawler = $anon->request('GET', '/');
        self::assertSame(
            ['Ana Sayfa', 'Ücretsiz Başla', 'Giriş Yap', 'Sınıflar', 'İçerik dünyası', 'Haberler', 'Blog', 'Öğretmenler', 'Kurumlar', 'Her ekranda', 'Gizlilik', 'Kullanım Koşulları', 'Çerez Politikası', 'Çocuk ve Veli Bilgilendirmesi', 'İletişim'],
            $this->texts($homeCrawler, 'footer a'),
        );
        $catalogCrawler = $anon->request('GET', '/dersler');
        self::assertSame(
            ['Ana Sayfa', 'Dersleri keşfet', 'Haberler', 'Blog', 'Giriş yap', 'Ücretsiz hesap oluştur', 'Gizlilik', 'Kullanım Koşulları', 'Çerez Politikası', 'Çocuk ve Veli Bilgilendirmesi'],
            $this->texts($catalogCrawler, 'footer a'),
        );
        $publicCrawler = $anon->request('GET', '/haberler');
        self::assertSame(
            ['Ana Sayfa', 'Sınıflar', 'Haberler', 'Blog', 'Okullar için', 'Öğretmenler ve veliler', 'Giriş Yap', 'Kayıt Ol', 'Gizlilik', 'Kullanım Koşulları', 'Çerez Politikası', 'Çocuk ve Veli Bilgilendirmesi'],
            $this->texts($publicCrawler, 'footer a'),
        );

        $this->assertMenuFooterRowCount(0);
        $this->assertHomeSectionsRowCount(0);

        // Unauthorized roles cannot see nav link or open GET, preview GET, or POST.
        foreach ([
            [$admin, true],
            [$moderator, false],
            [$teacher, false],
            [$student, false],
        ] as [$account, $hasAdminShell]) {
            $client = $this->browser();
            $this->submitLogin($client, $account->getEmail());
            if ($hasAdminShell) {
                $client->request('GET', '/yonetim');
                self::assertResponseIsSuccessful();
                self::assertSelectorNotExists('a[href="/yonetim/bolum/menu-footer"]');
            }
            $client->request('GET', '/yonetim/bolum/menu-footer');
            self::assertResponseStatusCodeSame(403);
            $client->request('GET', '/yonetim/bolum/menu-footer/gorunum');
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', '/yonetim/bolum/menu-footer', [
                '_token' => 'invalid',
                'expected_version' => '0',
                'groups' => $this->defaultGroupsPayload(),
                'visibility' => $this->defaultVisibilityPayload(),
            ]);
            self::assertResponseStatusCodeSame(403);
        }

        // Unverified SuperAdmin fails form login and even with an authenticated session receives 403.
        $unverifiedLoginClient = $this->browser();
        $this->submitLogin($unverifiedLoginClient, $unverifiedSa->getEmail());
        $unverifiedLoginClient->request('GET', '/yonetim/bolum/menu-footer');
        self::assertResponseRedirects('/giris');

        $unverifiedSessionClient = $this->browser();
        $unverifiedSessionClient->loginUser($unverifiedSa);
        $unverifiedSessionClient->request('GET', '/yonetim/bolum/menu-footer');
        self::assertResponseStatusCodeSame(403);
        $unverifiedSessionClient->request('GET', '/yonetim/bolum/menu-footer/gorunum');
        self::assertResponseStatusCodeSame(403);
        $unverifiedSessionClient->request('POST', '/yonetim/bolum/menu-footer', [
            '_token' => 'invalid',
            'expected_version' => '0',
            'groups' => $this->defaultGroupsPayload(),
            'visibility' => $this->defaultVisibilityPayload(),
        ]);
        self::assertResponseStatusCodeSame(403);

        // Anonymous redirects off admin & preview routes.
        self::getClient($anon);
        $anon->request('GET', '/yonetim/bolum/menu-footer');
        self::assertResponseRedirects('/giris');
        $anon->request('GET', '/yonetim/bolum/menu-footer/gorunum');
        self::assertResponseRedirects('/giris');
        $anon->request('POST', '/yonetim/bolum/menu-footer');
        self::assertResponseRedirects('/giris');

        // Step 2: Two SuperAdmin sessions open the screen concurrently (both see version 0).
        $saOneClient = $this->browser();
        $this->submitLogin($saOneClient, $saOne->getEmail());
        $saOneClient->request('GET', '/yonetim');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#panel-sidebar a[href="/yonetim/bolum/menu-footer"]');
        self::assertSelectorTextContains('a.admin-mini-link[href="/yonetim/bolum/menu-footer"]', 'Çalışıyor');

        $saOneCrawler = $saOneClient->request('GET', '/yonetim/bolum/menu-footer');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex, nofollow');
        self::assertSelectorTextContains('[data-testid="menu-footer-layout-state"]', 'Kod varsayılanı etkin');
        self::assertSelectorTextSame('[data-testid="menu-footer-version"]', '0');
        self::assertSelectorTextContains('[data-testid="menu-footer-row-header_home"]', 'Sabit ilk konum');
        self::assertSelectorTextContains('[data-testid="menu-footer-row-footer_legal_privacy"]', 'Zorunlu ve kilitli');

        // Read-only preview stays non-mutating and no-store.
        $this->assertMenuFooterRowCount(0);
        $previewCrawler = $saOneClient->request('GET', '/yonetim/bolum/menu-footer/gorunum');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex, nofollow');
        self::assertSame(1, $previewCrawler->filter('h1')->count());
        self::assertSame(self::DEFAULT_NAV_LABELS, $this->texts($previewCrawler, '[data-testid="preview-shared-header"] nav a'));
        $this->assertMenuFooterRowCount(0);

        $saTwoClient = $this->browser();
        $this->submitLogin($saTwoClient, $saTwo->getEmail());
        $saTwoCrawler = $saTwoClient->request('GET', '/yonetim/bolum/menu-footer');
        self::assertResponseIsSuccessful();
        $saTwoCsrf = (string) $saTwoCrawler->filter('form.admin-menu-footer-form input[name="_token"]')->attr('value');
        $saTwoVersion = (string) $saTwoCrawler->filter('form.admin-menu-footer-form input[name="expected_version"]')->attr('value');
        self::assertSame('0', $saTwoVersion);

        $saOneCsrf = (string) $saOneCrawler->filter('form.admin-menu-footer-form input[name="_token"]')->attr('value');
        $saOneVersion = (string) $saOneCrawler->filter('form.admin-menu-footer-form input[name="expected_version"]')->attr('value');
        self::assertSame('0', $saOneVersion);

        // Missing CSRF rejected with 403 and writes nothing.
        self::getClient($saOneClient);
        $saOneClient->request('POST', '/yonetim/bolum/menu-footer', [
            'expected_version' => '0',
            'groups' => $this->defaultGroupsPayload(),
            'visibility' => $this->defaultVisibilityPayload(),
        ]);
        self::assertResponseStatusCodeSame(403);
        $this->assertMenuFooterRowCount(0);

        // Invalid expected_version returns 422 without writing.
        $saOneClient->request('POST', '/yonetim/bolum/menu-footer', [
            '_token' => $saOneCsrf,
            'expected_version' => 'abc',
            'groups' => $this->defaultGroupsPayload(),
            'visibility' => $this->defaultVisibilityPayload(),
        ]);
        self::assertResponseStatusCodeSame(422);
        $this->assertMenuFooterRowCount(0);

        // Step 4 validations: unknown group, missing group, unknown item, duplicate item, wrong group, missing item, locked move, locked hide.
        $baseGroups = $this->defaultGroupsPayload();
        $baseVisibility = $this->defaultVisibilityPayload();

        $invalidPayloads = [
            'unknown_group' => [
                'groups' => array_merge($baseGroups, ['sahte_grup' => ['x']]),
                'visibility' => $baseVisibility,
            ],
            'missing_group' => [
                'groups' => array_diff_key($baseGroups, [MenuFooterCatalog::GROUP_FOOTER_LEGAL => true]),
                'visibility' => $baseVisibility,
            ],
            'unknown_item' => [
                'groups' => array_merge($baseGroups, [MenuFooterCatalog::GROUP_HEADER => ['header_home', 'header_catalog', 'hacked_item']]),
                'visibility' => $baseVisibility,
            ],
            'duplicate_item_within_group' => [
                'groups' => array_merge($baseGroups, [MenuFooterCatalog::GROUP_HEADER => ['header_home', 'header_catalog', 'header_catalog']]),
                'visibility' => $baseVisibility,
            ],
            'wrong_group_item_in_footer' => [
                'groups' => array_merge($baseGroups, [
                    MenuFooterCatalog::GROUP_HEADER => ['header_home', 'header_news'],
                    MenuFooterCatalog::GROUP_FOOTER_EXPLORE => ['footer_home', 'header_catalog', 'footer_catalog', 'footer_showcase', 'footer_news', 'footer_blog'],
                ]),
                'visibility' => $baseVisibility,
            ],
            'wrong_group_footer_in_header' => [
                'groups' => array_merge($baseGroups, [
                    MenuFooterCatalog::GROUP_HEADER => ['header_home', 'header_catalog', 'footer_blog'],
                ]),
                'visibility' => $baseVisibility,
            ],
            'missing_item_in_group' => [
                'groups' => array_merge($baseGroups, [MenuFooterCatalog::GROUP_HEADER => ['header_home', 'header_catalog']]),
                'visibility' => $baseVisibility,
            ],
            'move_locked_header_home' => [
                'groups' => array_merge($baseGroups, [MenuFooterCatalog::GROUP_HEADER => ['header_catalog', 'header_home', 'header_news']]),
                'visibility' => $baseVisibility,
            ],
            'move_locked_footer_home' => [
                'groups' => array_merge($baseGroups, [MenuFooterCatalog::GROUP_FOOTER_EXPLORE => ['footer_catalog', 'footer_home', 'footer_showcase', 'footer_news', 'footer_blog']]),
                'visibility' => $baseVisibility,
            ],
            'move_locked_legal_item' => [
                'groups' => array_merge($baseGroups, [MenuFooterCatalog::GROUP_FOOTER_LEGAL => ['footer_legal_terms', 'footer_legal_privacy', 'footer_legal_cookies', 'footer_legal_children']]),
                'visibility' => $baseVisibility,
            ],
            'hide_locked_header_home' => [
                'groups' => $baseGroups,
                'visibility' => array_merge($baseVisibility, ['header_home' => '0']),
            ],
            'hide_locked_footer_login' => [
                'groups' => $baseGroups,
                'visibility' => array_merge($baseVisibility, ['footer_login' => '0']),
            ],
            'hide_locked_footer_register' => [
                'groups' => $baseGroups,
                'visibility' => array_merge($baseVisibility, ['footer_register' => '0']),
            ],
            'hide_locked_legal_privacy' => [
                'groups' => $baseGroups,
                'visibility' => array_merge($baseVisibility, ['footer_legal_privacy' => '0']),
            ],
            'invalid_visibility_value' => [
                'groups' => $baseGroups,
                'visibility' => array_merge($baseVisibility, ['footer_blog' => 'evet']),
            ],
            'missing_visibility_key' => [
                'groups' => $baseGroups,
                'visibility' => array_diff_key($baseVisibility, ['footer_blog' => true]),
            ],
        ];

        foreach ($invalidPayloads as $case => $data) {
            self::getClient($saOneClient);
            $saOneClient->request('POST', '/yonetim/bolum/menu-footer', [
                '_token' => $saOneCsrf,
                'expected_version' => '0',
                'groups' => $data['groups'],
                'visibility' => $data['visibility'],
            ]);
            self::assertResponseStatusCodeSame(422, 'Expected 422 for case '.$case);
            $this->assertMenuFooterRowCount(0);
        }

        // Valid save: swap movable header links (Haberler before Sınıflar) and hide optional footer item (Blog).
        $updatedGroups = array_merge($baseGroups, [
            MenuFooterCatalog::GROUP_HEADER => ['header_home', 'header_news', 'header_catalog'],
        ]);
        $updatedVisibility = array_merge($baseVisibility, ['footer_blog' => '0']);

        self::getClient($saOneClient);
        $saOneClient->request('POST', '/yonetim/bolum/menu-footer', [
            '_token' => $saOneCsrf,
            'expected_version' => '0',
            'groups' => $updatedGroups,
            'visibility' => $updatedVisibility,
        ]);
        self::assertResponseRedirects('/yonetim/bolum/menu-footer', 303);
        $saOneClient->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.admin-flash--success', 'Menü ve alt bilgi düzeni kaydedildi.');
        self::assertSelectorTextContains('[data-testid="menu-footer-layout-state"]', 'Özel düzen etkin');
        self::assertSelectorTextSame('[data-testid="menu-footer-version"]', '1');

        $this->assertMenuFooterRowCount(1);
        $this->assertHomeSectionsRowCount(0); // #250 record untouched!
        $this->assertAuditRecorded($saOne, 1, ['header_home', 'header_news', 'header_catalog'], ['footer_blog']);

        // Step 3: Separate anonymous browser context immediately sees the updated order in desktop AND mobile drawer,
        // hidden footer Blog item absent from DOM across all shells, and all remaining routes/links working.
        $anonUpdated = $this->browser();
        foreach ([
            '/' => '/',
            '/dersler' => '/dersler',
            '/haberler' => '/haberler',
            '/blog' => null,
            '/soru-cevap' => null,
            '/giris' => null,
            '/gizlilik' => null,
        ] as $path => $expectedCurrent) {
            $crawler = $anonUpdated->request('GET', $path);
            self::assertResponseIsSuccessful($path);
            foreach (['nav[aria-label="Ana menü"]', 'nav[aria-label="Mobil ana menü"]'] as $navSel) {
                self::assertSame(['Ana Sayfa', 'Haberler', 'Sınıflar'], $this->texts($crawler, $navSel.' a'), $path);
                self::assertSame(['/', '/haberler', '/dersler'], $this->attrs($crawler, $navSel.' a'), $path);
                $current = $this->attrs($crawler, $navSel.' a[aria-current="page"]');
                self::assertSame(null === $expectedCurrent ? [] : [$expectedCurrent], $current, $path);
            }
            self::assertSame(0, $crawler->filter('footer a[href="/blog"]')->count(), $path.' hidden footer_blog still in DOM');
            self::assertGreaterThan(0, $crawler->filter('footer a[href="/haberler"]')->count(), $path);
            self::assertGreaterThan(0, $crawler->filter('footer a[href="/dersler"]')->count(), $path);
            self::assertGreaterThan(0, $crawler->filter('footer a[href="/gizlilik"]')->count(), $path);
            self::assertGreaterThan(0, $crawler->filter('footer a[href="/giris"]')->count(), $path);
            self::assertGreaterThan(0, $crawler->filter('footer a[href="/kayit"]')->count(), $path);
        }

        // Step 4b: Stale form in SuperAdmin Session 2 (expected_version = 0) returns 409 Conflict and never overwrites Session 1.
        self::getClient($saTwoClient);
        $saTwoClient->request('POST', '/yonetim/bolum/menu-footer', [
            '_token' => $saTwoCsrf,
            'expected_version' => $saTwoVersion,
            'groups' => $baseGroups,
            'visibility' => array_merge($baseVisibility, ['footer_news' => '0']),
        ]);
        self::assertResponseStatusCodeSame(409);
        self::assertSelectorTextContains('[data-testid="menu-footer-error"]', 'güncellendi');
        self::assertSelectorTextSame('[data-testid="menu-footer-version"]', '1');

        self::getClient($anonUpdated);
        $stillUpdated = $anonUpdated->request('GET', '/');
        self::assertSame(['Ana Sayfa', 'Haberler', 'Sınıflar'], $this->texts($stillUpdated, 'nav[aria-label="Ana menü"] a'));
        self::assertSame(0, $stillUpdated->filter('footer a[href="/blog"]')->count());

        // Resilient forward/corrupt DB protection: inject obsolete/corrupt keys into persisted JSON -> public GET stays 200.
        $this->injectCorruptLayoutJson();
        $resilientAnon = $this->browser();
        foreach (['/', '/dersler', '/haberler', '/gizlilik'] as $path) {
            $resilientCrawler = $resilientAnon->request('GET', $path);
            self::assertResponseIsSuccessful($path);
            self::assertStringNotContainsString('eski-sahte-oge', (string) $resilientAnon->getResponse()->getContent());
            self::assertSame(['Ana Sayfa', 'Haberler', 'Sınıflar'], $this->texts($resilientCrawler, 'nav[aria-label="Ana menü"] a'));
        }

        // Signed-in visitor keeps updated nav order, Hesabım, and CSRF logout across shells.
        $signedStudent = $this->browser();
        $this->submitLogin($signedStudent, $student->getEmail());
        foreach (['/', '/dersler', '/haberler', '/gizlilik'] as $path) {
            $studentCrawler = $signedStudent->request('GET', $path);
            self::assertResponseIsSuccessful($path);
            self::assertSame(['Ana Sayfa', 'Haberler', 'Sınıflar'], $this->texts($studentCrawler, 'nav[aria-label="Ana menü"] a'), $path);
            self::assertGreaterThan(0, $studentCrawler->filter('.site-header__actions a[href="/hesabim"]')->count(), $path);
            self::assertCount(1, $studentCrawler->filter('.site-header__actions form.logout-form[action="/cikis"][method="post"]'), $path);
        }

        // Step 5: SuperAdmin reloads and restores defaults (version = 2). Public shells return cleanly to defaults.
        self::getClient($saOneClient);
        $saReload = $saOneClient->request('GET', '/yonetim/bolum/menu-footer');
        self::assertResponseIsSuccessful();
        $restoreCsrf = (string) $saReload->filter('form.admin-menu-footer-form input[name="_token"]')->attr('value');
        $restoreVersion = (string) $saReload->filter('form.admin-menu-footer-form input[name="expected_version"]')->attr('value');
        self::assertSame('1', $restoreVersion);

        $saOneClient->request('POST', '/yonetim/bolum/menu-footer', [
            '_token' => $restoreCsrf,
            'expected_version' => $restoreVersion,
            'groups' => $baseGroups,
            'visibility' => $baseVisibility,
        ]);
        self::assertResponseRedirects('/yonetim/bolum/menu-footer', 303);
        $saOneClient->followRedirect();
        self::assertSelectorTextContains('.admin-flash--success', 'Menü ve alt bilgi düzeni kaydedildi.');
        self::assertSelectorTextContains('[data-testid="menu-footer-layout-state"]', 'Kod varsayılanı etkin');
        self::assertSelectorTextSame('[data-testid="menu-footer-version"]', '2');

        $anonRestored = $this->browser();
        foreach (['/', '/dersler', '/haberler', '/gizlilik'] as $path) {
            $restoredCrawler = $anonRestored->request('GET', $path);
            self::assertResponseIsSuccessful($path);
            self::assertSame(self::DEFAULT_NAV_LABELS, $this->texts($restoredCrawler, 'nav[aria-label="Ana menü"] a'), $path);
            self::assertSame(self::DEFAULT_NAV_LABELS, $this->texts($restoredCrawler, 'nav[aria-label="Mobil ana menü"] a'), $path);
            self::assertGreaterThan(0, $restoredCrawler->filter('footer a[href="/blog"]')->count(), $path);
        }
        $this->assertHomeSectionsRowCount(0);

        // Verify signed-in visitor CSRF logout still succeeds end-to-end.
        self::getClient($signedStudent);
        $signedHome = $signedStudent->request('GET', '/');
        $signedStudent->submit($signedHome->filter('.site-header__actions form.logout-form')->form());
        self::assertResponseRedirects();
        $signedStudent->followRedirect();
        $signedStudent->request('GET', '/hesabim');
        self::assertResponseRedirects('/giris');
    }

    public function testConcurrentInitialSaveRaceCreatesOnlySingleValidRecord(): void
    {
        $saOne = $this->createUser('menu_footer_race_sa1@example.com', UserRole::SuperAdmin);
        $saTwo = $this->createUser('menu_footer_race_sa2@example.com', UserRole::SuperAdmin);

        self::ensureKernelShutdown();
        self::bootKernel();
        $manager = static::getContainer()->get(MenuFooterLayoutManager::class);
        self::assertInstanceOf(MenuFooterLayoutManager::class, $manager);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        $customGroupsOne = array_merge($this->defaultGroupsPayload(), [
            MenuFooterCatalog::GROUP_HEADER => ['header_home', 'header_news', 'header_catalog'],
        ]);
        $customVisibilityTwo = array_merge($this->defaultVisibilityPayload(), ['footer_blog' => '0']);

        $firstResult = $manager->save($saOne->getId(), 0, $customGroupsOne, $this->defaultVisibilityPayload());
        self::assertTrue($firstResult->changed);
        self::assertSame(1, $firstResult->version);

        $caughtConflict = false;
        try {
            $manager->save($saTwo->getId(), 0, $this->defaultGroupsPayload(), $customVisibilityTwo);
        } catch (MenuFooterLayoutException $e) {
            self::assertSame(MenuFooterLayoutException::REASON_CONFLICT, $e->reason());
            $caughtConflict = true;
        }
        self::assertTrue($caughtConflict, 'Second concurrent initial save at expected_version=0 must fail with conflict');
        self::assertTrue($em->isOpen(), 'EntityManager must remain open after conflict');

        $rowCount = (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM menu_footer_layouts');
        self::assertSame(1, $rowCount);

        self::ensureKernelShutdown();
    }

    /**
     * @return array<string, list<string>>
     */
    private function defaultGroupsPayload(): array
    {
        $groups = [];
        foreach (MenuFooterCatalog::groups() as $group) {
            $groups[$group->key] = MenuFooterCatalog::defaultKeysForGroup($group->key);
        }

        return $groups;
    }

    /**
     * @return array<string, string>
     */
    private function defaultVisibilityPayload(): array
    {
        $map = [];
        foreach (MenuFooterCatalog::items() as $item) {
            $map[$item->key] = $item->defaultVisible ? '1' : '0';
        }

        return $map;
    }

    /**
     * @return list<string>
     */
    private function texts(Crawler $crawler, string $selector): array
    {
        return $crawler->filter($selector)->each(static fn (Crawler $node): string => trim($node->text()));
    }

    /**
     * @return list<string>
     */
    private function attrs(Crawler $crawler, string $selector): array
    {
        return $crawler->filter($selector)->each(static fn (Crawler $node): string => (string) $node->attr('href'));
    }

    private function assertMenuFooterRowCount(int $expected): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var MenuFooterLayoutRepository $repo */
        $repo = static::getContainer()->get(MenuFooterLayoutRepository::class);
        $row = $repo->findDefault();
        if (0 === $expected) {
            self::assertNull($row);
        } else {
            self::assertInstanceOf(MenuFooterLayout::class, $row);
        }
        self::ensureKernelShutdown();
    }

    private function assertHomeSectionsRowCount(int $expected): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var HomepageSectionLayoutRepository $repo */
        $repo = static::getContainer()->get(HomepageSectionLayoutRepository::class);
        $row = $repo->findDefault();
        if (0 === $expected) {
            self::assertNull($row);
        } else {
            self::assertNotNull($row);
        }
        self::ensureKernelShutdown();
    }

    /**
     * @param list<string> $expectedHeaderOrder
     * @param list<string> $expectedHidden
     */
    private function assertAuditRecorded(User $actor, int $expectedVersion, array $expectedHeaderOrder, array $expectedHidden): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var SecurityAuditEventRepository $repo */
        $repo = static::getContainer()->get(SecurityAuditEventRepository::class);
        $events = $repo->findBy(['action' => SecurityAuditAction::MenuFooterUpdated], ['occurredAt' => 'DESC']);
        self::assertNotEmpty($events);
        $latest = $events[0];
        self::assertTrue($latest->getActorUser()?->getId()->equals($actor->getId()));
        $meta = $latest->getMetadata();
        self::assertSame($expectedVersion, $meta['version'] ?? null);
        self::assertSame($expectedHeaderOrder, $meta['header_order'] ?? null);
        self::assertSame($expectedHidden, $meta['hidden_item_keys'] ?? null);
        self::assertIsArray($meta['footer_explore_order'] ?? null);
        self::assertIsArray($meta['footer_guidance_order'] ?? null);
        self::assertIsInt($meta['visible_item_count'] ?? null);
        self::ensureKernelShutdown();
    }

    private function injectCorruptLayoutJson(): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        /** @var MenuFooterLayoutRepository $repo */
        $repo = static::getContainer()->get(MenuFooterLayoutRepository::class);
        $layout = $repo->findDefault();
        self::assertInstanceOf(MenuFooterLayout::class, $layout);
        /** @var array<string, mixed> $config */
        $config = $layout->getLayoutConfig();
        $config['eski_grup'] = [['key' => 'eski-sahte-oge', 'visible' => true]];
        $header = $config[MenuFooterCatalog::GROUP_HEADER] ?? [];
        if (!\is_array($header)) {
            $header = [];
        }
        $header[] = ['key' => 'eski-sahte-oge', 'visible' => true];
        $config[MenuFooterCatalog::GROUP_HEADER] = $header;
        $em->getConnection()->executeStatement(
            'UPDATE menu_footer_layouts SET layout_config = :cfg WHERE layout_key = :k',
            [
                'cfg' => json_encode($config, \JSON_THROW_ON_ERROR),
                'k' => MenuFooterLayout::DEFAULT_KEY,
            ],
        );
        self::ensureKernelShutdown();
    }

    private function browser(): KernelBrowser
    {
        self::ensureKernelShutdown();

        return static::createClient();
    }

    private function createUser(string $email, UserRole $role, bool $verified = true): User
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var UserFactory $factory */
        $factory = static::getContainer()->get(UserFactory::class);
        $initial = $role->isPrivilegedBootstrapRole() ? UserRole::Teacher : $role;
        $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', 'Ad', 'Yonetici', $initial);
        if ($verified) {
            $user->markEmailVerified(new \DateTimeImmutable('2026-01-01 00:00:00'));
            $user->transitionTo(UserStatus::Active);
        }
        if ($initial !== $role) {
            $user->addGlobalRole($role);
        }
        /** @var UserRepository $users */
        $users = static::getContainer()->get(UserRepository::class);
        $users->save($user);
        self::ensureKernelShutdown();

        return $user;
    }

    private function submitLogin(KernelBrowser $client, string $email): void
    {
        $crawler = $client->request('GET', '/giris');
        $client->submit($crawler->selectButton('Giriş yap')->form([
            '_username' => $email,
            '_password' => 'Guclu-Parola-123!',
        ]));
        $client->followRedirect();
    }

    private function cleanup(): void
    {
        try {
            self::ensureKernelShutdown();
            self::bootKernel();
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $conn = $em->getConnection();
            $schema = $conn->createSchemaManager();
            if ($schema->tablesExist(['menu_footer_layouts'])) {
                $conn->executeStatement('DELETE FROM menu_footer_layouts');
            }
            if ($schema->tablesExist(['security_audit_events'])) {
                $conn->executeStatement("DELETE FROM security_audit_events WHERE action = 'menu_footer_updated'");
            }
            if ($schema->tablesExist(['users'])) {
                $conn->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'menu_footer_%@example.com'");
            }
            if ($conn->isConnected()) {
                $conn->close();
            }
            self::ensureKernelShutdown();
        } catch (\Throwable) {
        }
    }
}
