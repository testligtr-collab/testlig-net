<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\SitePage;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\UserRepository;
use App\Service\Homepage\HomepageSeoResolver;
use App\Service\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class SitePageSeoFlowTest extends WebTestCase
{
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

    public function testPageSeoLifecycleFallbacksNegativesAndIsolation(): void
    {
        $this->createPrivilegedUser('page_seo_sa@example.com', UserRole::SuperAdmin);
        $this->createPrivilegedUser('page_seo_admin@example.com', UserRole::Admin);

        $sa = $this->browser();
        $this->submitLogin($sa, 'page_seo_sa@example.com');

        // Step 1: a page without SEO values publishes with the baseline metadata.
        $showPathA = $this->createPageViaForm($sa, [
            'title' => 'SEO Sayfa A Başlığı',
            'slug' => 'seo-sayfa-a',
            'summary' => 'A sayfası özeti burada yer alır.',
            'body' => 'A sayfasının gövde metni burada yer alır ve yayımlanır.',
            'seo_title' => '',
            'seo_description' => '',
        ]);
        $this->publishViaShowPage($sa, $showPathA);

        $anon = $this->browser();
        $anon->request('GET', '/sayfalar/seo-sayfa-a');
        self::assertResponseIsSuccessful();
        $this->assertPageMeta($anon, 'SEO Sayfa A Başlığı — Testlig', 'A sayfası özeti burada yer alır.');
        self::assertSelectorTextContains('h1', 'SEO Sayfa A Başlığı');
        $anon->request('GET', '/sitemap.xml');
        self::assertStringContainsString('/sayfalar/seo-sayfa-a', (string) $anon->getResponse()->getContent());

        // A second page proves values never leak between pages: B only overrides the title.
        $showPathB = $this->createPageViaForm($sa, [
            'title' => 'SEO Sayfa B Başlığı',
            'slug' => 'seo-sayfa-b',
            'summary' => 'B sayfası özeti burada yer alır.',
            'body' => 'B sayfasının gövde metni burada yer alır ve yayımlanır.',
            'seo_title' => 'B Özel Arama Başlığı',
            'seo_description' => '',
        ]);
        $this->publishViaShowPage($sa, $showPathB);

        self::getClient($anon);
        $anon->request('GET', '/sayfalar/seo-sayfa-b');
        $this->assertPageMeta($anon, 'B Özel Arama Başlığı', 'B sayfası özeti burada yer alır.');
        self::assertSelectorTextContains('h1', 'SEO Sayfa B Başlığı');
        $anon->request('GET', '/sayfalar/seo-sayfa-a');
        $this->assertPageMeta($anon, 'SEO Sayfa A Başlığı — Testlig', 'A sayfası özeti burada yer alır.');

        // Step 2: unpublish A, set both SEO fields, republish under the same slug.
        $this->unpublishViaShowPage($sa, $showPathA);
        self::getClient($anon);
        $anon->request('GET', '/sayfalar/seo-sayfa-a');
        self::assertResponseStatusCodeSame(404);

        self::getClient($sa);
        $sa->request('GET', $showPathA.'/duzenle');
        self::assertResponseIsSuccessful();
        $sa->submit($sa->getCrawler()->selectButton('Değişiklikleri kaydet')->form([
            'seo_title' => 'A Özel Arama Başlığı',
            'seo_description' => 'A özel meta açıklaması burada.',
        ]));
        self::assertResponseStatusCodeSame(303);
        $this->publishViaShowPage($sa, $showPathA);

        self::getClient($anon);
        $anon->request('GET', '/sayfalar/seo-sayfa-a');
        $this->assertPageMeta($anon, 'A Özel Arama Başlığı', 'A özel meta açıklaması burada.');
        self::assertSelectorTextContains('h1', 'SEO Sayfa A Başlığı');
        // The visible crumb/menu label keeps using the page title, never the SEO title.
        self::assertSelectorTextContains('.public-page-crumb', 'SEO Sayfa A Başlığı');
        $html = (string) $anon->getResponse()->getContent();
        self::assertStringNotContainsString('A Özel Arama Başlığı', $this->visibleTextOf($html));

        // Step 3: clear only the title; the description keeps its own override.
        $this->unpublishViaShowPage($sa, $showPathA);
        self::getClient($sa);
        $sa->request('GET', $showPathA.'/duzenle');
        $sa->submit($sa->getCrawler()->selectButton('Değişiklikleri kaydet')->form([
            'seo_title' => '   ',
            'seo_description' => 'Yalnız açıklama özel kalır.',
        ]));
        self::assertResponseStatusCodeSame(303);
        $this->publishViaShowPage($sa, $showPathA);

        self::getClient($anon);
        $anon->request('GET', '/sayfalar/seo-sayfa-a');
        $this->assertPageMeta($anon, 'SEO Sayfa A Başlığı — Testlig', 'Yalnız açıklama özel kalır.');

        // Absent SEO fields (older form client) must not clear the stored values.
        $this->unpublishViaShowPage($sa, $showPathA);
        self::getClient($sa);
        $crawler = $sa->request('GET', $showPathA.'/duzenle');
        $token = (string) $crawler->filter('form.admin-pages-form input[name="_token"]')->attr('value');
        $version = (string) $crawler->filter('form.admin-pages-form input[name="expected_version"]')->attr('value');
        $status = (string) $crawler->filter('form.admin-pages-form input[name="expected_status"]')->attr('value');
        $sa->request('POST', $showPathA, [
            '_token' => $token,
            'expected_version' => $version,
            'expected_status' => $status,
            'title' => 'SEO Sayfa A Başlığı',
            'summary' => 'A sayfası özeti burada yer alır.',
            'body' => 'A sayfasının gövde metni burada yer alır ve yayımlanır.',
        ]);
        self::assertResponseStatusCodeSame(303);
        $this->publishViaShowPage($sa, $showPathA);

        self::getClient($anon);
        $anon->request('GET', '/sayfalar/seo-sayfa-a');
        $this->assertPageMeta($anon, 'SEO Sayfa A Başlığı — Testlig', 'Yalnız açıklama özel kalır.');

        // Step 4: negatives never write partially and the published output stays put.
        $this->unpublishViaShowPage($sa, $showPathA);

        $admin = $this->browser();
        $this->submitLogin($admin, 'page_seo_admin@example.com');
        $admin->request('POST', $showPathA, [
            'title' => 'Yetkisiz Deneme',
            'summary' => 'Yetkisiz özet metni burada.',
            'body' => 'Yetkisiz gövde metni burada yer alır.',
            'seo_title' => 'Yetkisiz SEO',
        ]);
        self::assertResponseStatusCodeSame(403);

        self::getClient($sa);
        $sa->request('POST', $showPathA, [
            'title' => 'SEO Sayfa A Başlığı',
            'summary' => 'A sayfası özeti burada yer alır.',
            'body' => 'A sayfasının gövde metni burada yer alır ve yayımlanır.',
            'seo_title' => 'CSRF denemesi',
        ]);
        self::assertResponseStatusCodeSame(403);

        foreach ([
            'long seo title' => ['seo_title' => str_repeat('a', 71)],
            'long seo description' => ['seo_description' => str_repeat('a', 301)],
            'html seo title' => ['seo_title' => '<b>Kalın</b> başlık'],
            'html seo description' => ['seo_description' => 'Açıklama <script>alert(1)</script>'],
        ] as $case => $overrides) {
            $sa->request('GET', $showPathA.'/duzenle');
            self::assertResponseIsSuccessful();
            $sa->submit($sa->getCrawler()->selectButton('Değişiklikleri kaydet')->form($overrides));
            self::assertResponseStatusCodeSame(422, $case);
        }

        // A stale edit form is rejected with 409 after a successful update.
        $sa->request('GET', $showPathA.'/duzenle');
        $staleForm = $sa->getCrawler()->selectButton('Değişiklikleri kaydet')->form();
        $sa->submit($sa->getCrawler()->selectButton('Değişiklikleri kaydet')->form([
            'seo_title' => 'Taze form başlığı',
        ]));
        self::assertResponseStatusCodeSame(303);
        $staleForm->setValues(['seo_title' => 'Eski form başlığı']);
        $sa->submit($staleForm);
        self::assertResponseStatusCodeSame(409);

        $this->publishViaShowPage($sa, $showPathA);
        self::getClient($anon);
        $anon->request('GET', '/sayfalar/seo-sayfa-a');
        $this->assertPageMeta($anon, 'Taze form başlığı', 'Yalnız açıklama özel kalır.');
        self::assertSelectorTextContains('h1', 'SEO Sayfa A Başlığı');

        // Step 5: clearing both fields returns the baseline metadata; other pages
        // and the homepage SEO defaults are untouched.
        $this->unpublishViaShowPage($sa, $showPathA);
        self::getClient($sa);
        $sa->request('GET', $showPathA.'/duzenle');
        $sa->submit($sa->getCrawler()->selectButton('Değişiklikleri kaydet')->form([
            'seo_title' => '',
            'seo_description' => '',
        ]));
        self::assertResponseStatusCodeSame(303);
        $this->publishViaShowPage($sa, $showPathA);

        self::getClient($anon);
        $anon->request('GET', '/sayfalar/seo-sayfa-a');
        $this->assertPageMeta($anon, 'SEO Sayfa A Başlığı — Testlig', 'A sayfası özeti burada yer alır.');
        $anon->request('GET', '/sayfalar/seo-sayfa-b');
        $this->assertPageMeta($anon, 'B Özel Arama Başlığı', 'B sayfası özeti burada yer alır.');
        $anon->request('GET', '/');
        self::assertSame(HomepageSeoResolver::DEFAULT_TITLE, $anon->getCrawler()->filter('head > title')->text());
        $anon->request('GET', '/sitemap.xml');
        $sitemap = (string) $anon->getResponse()->getContent();
        self::assertStringContainsString('/sayfalar/seo-sayfa-a', $sitemap);
        self::assertStringContainsString('/sayfalar/seo-sayfa-b', $sitemap);

        $this->assertSeoAuditTrail();
    }

    public function testLegacyNullSeoRowServesBaselineMetadata(): void
    {
        $this->createPrivilegedUser('page_seo_sa@example.com', UserRole::SuperAdmin);

        // A row created before the SEO columns existed carries NULL overrides.
        self::ensureKernelShutdown();
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        /** @var UserRepository $users */
        $users = static::getContainer()->get(UserRepository::class);
        $author = $users->findOneByNormalizedEmail('page_seo_sa@example.com');
        self::assertNotNull($author);
        $now = new \DateTimeImmutable('2026-12-03 09:00:00');
        $page = SitePage::createDraft($author, 'Eski Kayıt Sayfası', 'eski-kayit', 'Eski kayıt özeti burada.', 'Eski kayıt gövde metni burada yer alır.', $now);
        $page->markPublished($author, $now);
        $em->persist($page);
        $em->flush();
        self::ensureKernelShutdown();

        $anon = $this->browser();
        $anon->request('GET', '/sayfalar/eski-kayit');
        self::assertResponseIsSuccessful();
        $this->assertPageMeta($anon, 'Eski Kayıt Sayfası — Testlig', 'Eski kayıt özeti burada.');
        self::assertNull($this->storedSeo('eski-kayit')['seo_title']);
    }

    /**
     * @param array<string, string> $fields
     */
    private function createPageViaForm(KernelBrowser $sa, array $fields): string
    {
        self::getClient($sa);
        $sa->request('GET', '/yonetim/bolum/sayfalar/yeni');
        self::assertResponseIsSuccessful();
        $sa->submit($sa->getCrawler()->selectButton('Taslağı kaydet')->form($fields));
        self::assertResponseStatusCodeSame(303);
        $sa->followRedirect();

        return (string) parse_url((string) $sa->getRequest()->getUri(), \PHP_URL_PATH);
    }

    private function publishViaShowPage(KernelBrowser $sa, string $showPath): void
    {
        self::getClient($sa);
        $sa->request('GET', $showPath);
        self::assertResponseIsSuccessful();
        $sa->submit($sa->getCrawler()->selectButton('Yayımla')->form());
        self::assertResponseStatusCodeSame(303);
        $sa->followRedirect();
        self::assertSelectorTextContains('[data-testid="page-status-badge"]', 'Yayında');
    }

    private function unpublishViaShowPage(KernelBrowser $sa, string $showPath): void
    {
        self::getClient($sa);
        $sa->request('GET', $showPath);
        self::assertResponseIsSuccessful();
        $sa->submit($sa->getCrawler()->selectButton('Yayından kaldır')->form());
        self::assertResponseStatusCodeSame(303);
        $sa->followRedirect();
        self::assertSelectorTextContains('[data-testid="page-status-badge"]', 'Yayından kaldırıldı');
    }

    private function assertPageMeta(KernelBrowser $client, string $expectedTitle, string $expectedDescription): void
    {
        $crawler = $client->getCrawler();
        self::assertSame(1, $crawler->filter('head > title')->count(), 'exactly one <title>');
        self::assertSame($expectedTitle, $crawler->filter('head > title')->text());
        self::assertSame(1, $crawler->filter('head > meta[name="description"]')->count(), 'at most one meta description');
        self::assertSame($expectedDescription, (string) $crawler->filter('head > meta[name="description"]')->attr('content'));
        // Canonical and OG behaviour stay in their existing contract.
        self::assertSame(1, $crawler->filter('head > link[rel="canonical"]')->count());
    }

    private function visibleTextOf(string $html): string
    {
        $withoutHead = preg_replace('/<head>.*?<\/head>/s', '', $html) ?? $html;

        return strip_tags($withoutHead);
    }

    /**
     * @return array{seo_title: ?string, seo_description: ?string}
     */
    private function storedSeo(string $slug): array
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $row = $em->getConnection()->fetchAssociative(
            'SELECT seo_title, seo_description FROM site_pages WHERE slug = :slug',
            ['slug' => $slug],
        );
        self::assertIsArray($row);
        self::ensureKernelShutdown();

        return [
            'seo_title' => $row['seo_title'] ?? null,
            'seo_description' => $row['seo_description'] ?? null,
        ];
    }

    private function assertSeoAuditTrail(): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $rows = $em->getConnection()->fetchAllAssociative(
            "SELECT metadata FROM security_audit_events WHERE action = 'site_page_updated'",
        );
        self::assertNotSame([], $rows);
        $encoded = (string) json_encode(array_column($rows, 'metadata'));
        self::assertStringContainsString('changed_fields', $encoded);
        self::assertStringContainsString('seo_title', $encoded);
        // Raw SEO text must never reach the audit log.
        self::assertStringNotContainsString('A Özel Arama Başlığı', $encoded);
        self::assertStringNotContainsString('Yalnız açıklama özel kalır.', $encoded);
        self::assertStringNotContainsString('Taze form başlığı', $encoded);
        self::ensureKernelShutdown();
    }

    private function browser(): KernelBrowser
    {
        self::ensureKernelShutdown();

        return static::createClient();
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

    private function createPrivilegedUser(string $email, UserRole $role): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var UserFactory $factory */
        $factory = static::getContainer()->get(UserFactory::class);
        $initial = $role->isPrivilegedBootstrapRole() ? UserRole::Teacher : $role;
        $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', 'Ad', 'Min', $initial);
        $user->markEmailVerified(new \DateTimeImmutable('2026-01-01 00:00:00'));
        $user->transitionTo(UserStatus::Active);
        if ($initial !== $role) {
            $user->addGlobalRole($role);
        }
        /** @var UserRepository $users */
        $users = static::getContainer()->get(UserRepository::class);
        $users->save($user);
        self::ensureKernelShutdown();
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
            if ($schema->tablesExist(['site_pages'])) {
                $conn->executeStatement('DELETE FROM site_pages');
            }
            if ($schema->tablesExist(['security_audit_events'])) {
                $conn->executeStatement("DELETE FROM security_audit_events WHERE action LIKE 'site_page\\_%'");
            }
            if ($schema->tablesExist(['users'])) {
                $conn->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'page_seo_%@example.com'");
            }
            self::ensureKernelShutdown();
        } catch (\Throwable) {
        }
    }
}
