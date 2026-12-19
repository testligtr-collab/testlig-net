<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Enum\AccessPackageTargetType;
use App\Enum\UserRole;
use App\Service\AccessPackageManager;
use App\Tests\Support\AccessEntitlementDbCleanup;
use App\Tests\Support\CommerceDbCleanup;
use App\Tests\Support\CommerceScenario;
use App\Tests\Support\PlatformSettingsTestSupport;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Twig\Environment;

/**
 * X10 admin UI kit: shell (breadcrumb, menu search), the three sample pages and the shared components.
 */
final class AdminUiKitPagesTest extends WebTestCase
{
    use PlatformSettingsTestSupport;

    /**
     * Wording the product owner banned from user-visible admin text (technical details live in "Teknik bilgiler").
     *
     * @var list<string>
     */
    private const FORBIDDEN_TEXT = [
        'salt okunur', 'envanter', 'kayıt durumu', 'platform kapsamı', 'kod varsayılanı', 'sürüm 0',
        'UTC', '503', 'migration', 'yer tutucu', 'bu ekranda yoktur', 'depoya bağlanmaz',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanupPlatformSettings();
    }

    protected function tearDown(): void
    {
        $this->cleanupPlatformSettings();
        try {
            if (static::$booted) {
                $em = static::getContainer()->get(EntityManagerInterface::class);
                if ($em instanceof EntityManagerInterface) {
                    CommerceDbCleanup::deleteAll($em->getConnection());
                    AccessEntitlementDbCleanup::deleteAll($em->getConnection());
                    $em->getConnection()->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'auikit_%@example.com'");
                }
            }
        } catch (\Throwable) {
            self::ensureKernelShutdown();
        }
        parent::tearDown();
    }

    public function testShellHasBreadcrumbAndMenuSearchOnlyInTheTopBar(): void
    {
        $client = $this->loggedInClient($this->createUser('auikit_shell_sa_'.bin2hex(random_bytes(3)).'@example.com', UserRole::SuperAdmin));
        $client->request('GET', '/yonetim/bolum/ayarlar');
        self::assertResponseIsSuccessful();

        self::assertSelectorExists('.panel-topbar nav.aui-crumb[aria-label="Konum"]');
        self::assertSelectorTextContains('.panel-topbar .aui-crumb__current', 'Platform ayarları');
        self::assertSelectorExists('.panel-topbar .aui-crumb__current[aria-current="page"]');
        self::assertSelectorNotExists('.panel-content .admin-breadcrumb');
        self::assertSelectorNotExists('.panel-content .aui-crumb');

        self::assertSelectorExists('.panel-topbar input#admin-nav-search[data-admin-nav-target="search"]');
        self::assertStringContainsString('Menüde ara', (string) $client->getCrawler()->filter('#admin-nav-search')->attr('placeholder'));
        self::assertSelectorNotExists('#panel-sidebar #admin-nav-search');
        self::assertSelectorExists('.panel-shell[data-controller~="admin-nav"]');
        self::assertSelectorExists('.panel-topbar .admin-topbar-avatar');
    }

    public function testPackageListShowsRealCountsPlainTextAndNoCreateButton(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        CommerceDbCleanup::deleteAll($em->getConnection());
        AccessEntitlementDbCleanup::deleteAll($em->getConnection());
        $scenario = new CommerceScenario(static::getContainer(), $em);
        $sa = $scenario->superAdmin('auikit_pkg_sa_'.bin2hex(random_bytes(3)).'@example.com');
        $packages = $scenario->service(AccessPackageManager::class);
        $packages->create($sa, 'auikit_draft_zz', 'Taslak Deneme Paketi', null, AccessPackageTargetType::Individual, 30, null, 'create_auikit_draft');
        $scenario->activeVersion($sa, 'auikit'.strtr(bin2hex(random_bytes(3)), '0123456789', 'ghijklmnop'));
        $expected = $em->getConnection()->fetchAllKeyValue('SELECT status, COUNT(*) FROM access_packages GROUP BY status');
        self::ensureKernelShutdown();

        $client = $this->loggedInClient($sa);
        $crawler = $client->request('GET', '/yonetim/paketler');
        self::assertResponseIsSuccessful();

        $total = (int) array_sum(array_map('intval', $expected));
        self::assertSame((string) $total, trim($crawler->filter('[data-testid="packages-stat-total"]')->text()));
        self::assertSame((string) (int) ($expected['draft'] ?? 0), trim($crawler->filter('[data-testid="packages-stat-draft"]')->text()));
        self::assertSame((string) (int) ($expected['active'] ?? 0), trim($crawler->filter('[data-testid="packages-stat-active"]')->text()));
        self::assertSame((string) (int) ($expected['retired'] ?? 0), trim($crawler->filter('[data-testid="packages-stat-retired"]')->text()));
        self::assertGreaterThanOrEqual(2, $total);

        self::assertSelectorTextContains('h1', 'Paketler');
        self::assertSelectorTextContains('.aui-btn--create', '+ Yeni paket');
        self::assertSelectorExists('.aui-btn--create[href="/yonetim/paketler/yeni"]');
        self::assertSelectorNotExists('.panel-content .admin-breadcrumb');
        self::assertSelectorExists('.panel-topbar .aui-crumb');
        self::assertSelectorExists('table.aui-table thead th[scope="col"]');
        self::assertSelectorTextContains('.aui-table-card', 'Taslak Deneme Paketi');
        $this->assertNoForbiddenText($crawler->filter('.panel-content')->html());
    }

    public function testPackageDetailShowsChangeLogOnlyToSuperAdmin(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        CommerceDbCleanup::deleteAll($em->getConnection());
        AccessEntitlementDbCleanup::deleteAll($em->getConnection());
        $scenario = new CommerceScenario(static::getContainer(), $em);
        $sa = $scenario->superAdmin('auikit_detail_sa_'.bin2hex(random_bytes(3)).'@example.com');
        $package = $scenario->service(AccessPackageManager::class)->create(
            $sa,
            'auikit_detail_zz',
            'Ayrıntı Deneme Paketi',
            null,
            AccessPackageTargetType::Individual,
            30,
            null,
            'create_auikit_detail',
        );
        $path = '/yonetim/paketler/'.$package->getId()->toRfc4122();
        self::ensureKernelShutdown();

        $client = $this->loggedInClient($sa);
        $crawler = $client->request('GET', $path);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Ayrıntı Deneme Paketi');
        self::assertSelectorExists('a.aui-back[href="/yonetim/paketler"]');
        self::assertSelectorTextContains('[data-testid="package-timeline"]', 'Paket oluşturuldu');
        self::assertSelectorNotExists('.aui-btn--create');
        self::assertSelectorExists('details.aui-tech:not([open]) summary');
        $this->assertNoForbiddenText($crawler->filter('.panel-content')->html());

        $admin = $this->createUser('auikit_detail_admin_'.bin2hex(random_bytes(3)).'@example.com', UserRole::Admin);
        $adminClient = $this->loggedInClient($admin);
        $adminClient->request('GET', $path);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Ayrıntı Deneme Paketi');
        self::assertSelectorNotExists('[data-testid="package-timeline"]');
        self::assertSelectorNotExists('#pkg-timeline-heading');
    }

    public function testPlatformSettingsTabsKeepOneFormAndRememberTheSavedTab(): void
    {
        $client = $this->loggedInClient($this->createUser('auikit_tabs_sa_'.bin2hex(random_bytes(3)).'@example.com', UserRole::SuperAdmin));
        $crawler = $client->request('GET', '/yonetim/bolum/ayarlar');
        self::assertResponseIsSuccessful();

        self::assertSelectorExists('.aui-tabs[aria-label="Ayar bölümleri"] a[aria-current="page"]');
        self::assertSame('Bakım modu', trim($crawler->filter('.aui-tabs a[aria-current="page"]')->text()));
        self::assertCount(5, $crawler->filter('.aui-tabs a.aui-tabs__link'));
        self::assertCount(1, $crawler->filter('.aui-split__main[method="post"]'));
        self::assertCount(5, $crawler->filter('[data-admin-tabs-target="panel"]'));
        self::assertSelectorExists('#ayar-duyuru[hidden]');
        self::assertSelectorExists('#ayar-ozellikler[hidden]');
        self::assertSelectorExists('#ayar-depolama[hidden]');
        self::assertSelectorNotExists('#ayar-bakim[hidden]');
        self::assertSelectorExists('details.aui-tech:not([open]) [data-testid="platform-settings-version"]');
        self::assertSelectorNotExists('.aui-btn--create');
        $this->assertNoForbiddenText($this->visibleHtml($crawler->filter('.panel-content')->html()));

        $crawler = $client->request('GET', '/yonetim/bolum/ayarlar?sekme=ozellikler');
        self::assertSame('Özellikler', trim($crawler->filter('.aui-tabs a[aria-current="page"]')->text()));
        self::assertSelectorNotExists('#ayar-ozellikler[hidden]');
        self::assertSelectorExists('#ayar-bakim[hidden]');

        // Saving from the features tab keeps that tab open on the next screen (no other URL change).
        $form = $crawler->filter('.aui-split__main')->form();
        $form['active_tab'] = 'ozellikler';
        // "news" is the fifth checkbox of features[]; untick it (the others stay ticked).
        $boxes = $form['features'];
        self::assertIsArray($boxes);
        self::assertInstanceOf(ChoiceFormField::class, $boxes[4]);
        $boxes[4]->untick();
        $client->submit($form);
        self::assertResponseRedirects('/yonetim/bolum/ayarlar');
        $crawler = $client->followRedirect();
        self::assertSame('Özellikler', trim($crawler->filter('.aui-tabs a[aria-current="page"]')->text()));
        self::assertSelectorNotExists('[data-testid="platform-feature-news"][checked]');
    }

    public function testComponentsRenderAccessibleMarkup(): void
    {
        self::bootKernel();
        $twig = static::getContainer()->get('twig');
        self::assertInstanceOf(Environment::class, $twig);

        $field = $twig->render('admin/_ui/field.html.twig', [
            'id' => 'f-name', 'name' => 'name', 'label' => 'Ad', 'value' => 'x', 'required' => true,
            'help' => 'Kısa yardım.', 'error' => 'Bu alan boş bırakılamaz.',
        ]);
        self::assertStringContainsString('aria-invalid="true"', $field);
        self::assertStringContainsString('aria-describedby="f-name-help f-name-error"', $field);
        self::assertStringContainsString('aui-error" id="f-name-error"', $field);
        self::assertStringContainsString('aui-field--error', $field);

        $clean = $twig->render('admin/_ui/field.html.twig', ['id' => 'f-ok', 'name' => 'ok', 'label' => 'Tamam']);
        self::assertStringNotContainsString('aria-invalid', $clean);

        $notice = $twig->render('admin/_ui/notice.html.twig', ['tone' => 'error', 'title' => 'Hata', 'body' => 'Kaydedilemedi.']);
        self::assertStringContainsString('role="alert"', $notice);
        self::assertStringNotContainsString('role="alert"', $twig->render('admin/_ui/notice.html.twig', ['tone' => 'info', 'body' => 'Bilgi.']));

        $tabs = $twig->render('admin/_ui/tabs.html.twig', [
            'aria_label' => 'Bölümler',
            'items' => [
                ['id' => 'a', 'label' => 'Birinci', 'href' => '/a', 'current' => true],
                ['id' => 'b', 'label' => 'İkinci', 'href' => '/b', 'current' => false],
            ],
        ]);
        self::assertSame(1, substr_count($tabs, 'aria-current="page"'));
        self::assertStringContainsString('aui-tabs__link', $tabs);

        $chip = $twig->render('admin/_ui/status_chip.html.twig', ['code' => 'published']);
        self::assertStringContainsString('Yayında', $chip);
        self::assertStringContainsString('aui-chip--success', $chip);

        $header = $twig->render('admin/_ui/page_header.html.twig', [
            'title' => 'Başlık',
            'description' => 'Tek cümle.',
            'actions' => [
                ['kind' => 'create', 'label' => 'Birinci ekle', 'href' => '/1'],
                ['kind' => 'create', 'label' => 'İkinci ekle', 'href' => '/2'],
                ['kind' => 'secondary', 'label' => 'Başka', 'href' => '/3'],
            ],
        ]);
        self::assertSame(1, substr_count($header, 'aui-btn--create'));
        self::assertStringContainsString('Birinci ekle', $header);
        self::assertStringNotContainsString('İkinci ekle', $header);

        $choice = $twig->render('admin/_ui/choice_card.html.twig', ['kind' => 'checkbox', 'name' => 'c', 'value' => '1', 'title' => 'Seç', 'checked' => true]);
        self::assertStringContainsString('type="checkbox"', $choice);
        self::assertStringContainsString(' checked', $choice);
    }

    private function assertNoForbiddenText(string $html): void
    {
        $text = html_entity_decode(strip_tags($html), \ENT_QUOTES | \ENT_HTML5);
        foreach (self::FORBIDDEN_TEXT as $word) {
            self::assertStringNotContainsStringIgnoringCase($word, $text, \sprintf('Yasaklı ifade görünüyor: %s', $word));
        }
    }

    /** Drops closed "Teknik bilgiler" disclosures: technical details are allowed only there. */
    private function visibleHtml(string $html): string
    {
        return (string) preg_replace('#<details\b.*?</details>#s', '', $html);
    }
}
