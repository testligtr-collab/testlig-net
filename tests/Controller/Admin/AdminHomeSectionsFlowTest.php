<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Entity\HomepageSectionLayout;
use App\Entity\User;
use App\Enum\GradeLevel;
use App\Enum\SecurityAuditAction;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Homepage\HomepageSectionCatalog;
use App\Repository\HomepageSectionLayoutRepository;
use App\Repository\SecurityAuditEventRepository;
use App\Repository\UserRepository;
use App\Service\CatalogWriteService;
use App\Service\News\NewsArticleManager;
use App\Service\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class AdminHomeSectionsFlowTest extends WebTestCase
{
    private const DEFAULT_SECTION_IDS = ['siniflar', 'seviyeler', 'vitrin', 'icerikler', 'ogretmenler', 'kurumlar', 'her-ekran', 'haberler'];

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

    public function testEndToEndFlowAuthorizationValidationConcurrencyAndRestore(): void
    {
        $saOne = $this->createUser('home_sec_sa1@example.com', UserRole::SuperAdmin);
        $saTwo = $this->createUser('home_sec_sa2@example.com', UserRole::SuperAdmin);
        $admin = $this->createUser('home_sec_admin@example.com', UserRole::Admin);
        $moderator = $this->createUser('home_sec_mod@example.com', UserRole::Moderator);
        $teacher = $this->createUser('home_sec_teacher@example.com', UserRole::Teacher);
        $student = $this->createUser('home_sec_student@example.com', UserRole::Student);
        $unverifiedSa = $this->createUser('home_sec_unverified_sa@example.com', UserRole::SuperAdmin, verified: false);

        $this->seedPublishedNewsAndCatalog($admin, $saOne);

        // Step 1: Without any DB layout record, anonymous GET / preserves defaults, cache policy, news, blog, qna & grade catalog.
        $anon = $this->browser();
        $crawler = $anon->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('no-store', (string) $anon->getResponse()->headers->get('Cache-Control'));
        self::assertSame(self::DEFAULT_SECTION_IDS, $this->sectionIds($crawler));
        self::assertSelectorExists('#haberler a[href="/blog"]');
        self::assertSelectorExists('#haberler a[href="/haberler"]');
        self::assertSelectorTextContains('#haberler', 'Ana Sayfa Kontrol Haberi');
        self::assertSelectorExists('#vitrin #soru-cevap a[href="/soru-cevap"]');
        self::assertSelectorExists('#siniflar a[href="/dersler/1"]');
        self::assertSelectorExists('#seviyeler a[href="/dersler/1"]');

        // Verify zero rows exist in homepage_section_layouts after initial GET.
        $this->assertLayoutRowCount(0);

        // Unauthorized roles (real login) receive 403 on GET, preview GET, and POST, and see no menu link.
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
                self::assertSelectorNotExists('a[href="/yonetim/bolum/ana-sayfa"]');
            }
            $client->request('GET', '/yonetim/bolum/ana-sayfa');
            self::assertResponseStatusCodeSame(403);
            $client->request('GET', '/yonetim/bolum/ana-sayfa/gorunum');
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', '/yonetim/bolum/ana-sayfa', [
                '_token' => 'invalid',
                'expected_version' => '0',
                'order' => HomepageSectionCatalog::keys(),
                'visibility' => $this->defaultVisibilityMap(),
            ]);
            self::assertResponseStatusCodeSame(403);
        }

        // Unverified SuperAdmin cannot log in via form and, even with an authenticated session, receives 403.
        $unverifiedLoginClient = $this->browser();
        $this->submitLogin($unverifiedLoginClient, $unverifiedSa->getEmail());
        $unverifiedLoginClient->request('GET', '/yonetim/bolum/ana-sayfa');
        self::assertResponseRedirects('/giris');

        $unverifiedSessionClient = $this->browser();
        $unverifiedSessionClient->loginUser($unverifiedSa);
        $unverifiedSessionClient->request('GET', '/yonetim/bolum/ana-sayfa');
        self::assertResponseStatusCodeSame(403);
        $unverifiedSessionClient->request('GET', '/yonetim/bolum/ana-sayfa/gorunum');
        self::assertResponseStatusCodeSame(403);
        $unverifiedSessionClient->request('POST', '/yonetim/bolum/ana-sayfa', [
            '_token' => 'invalid',
            'expected_version' => '0',
            'order' => HomepageSectionCatalog::keys(),
            'visibility' => $this->defaultVisibilityMap(),
        ]);
        self::assertResponseStatusCodeSame(403);

        // Anonymous cannot access admin management or preview routes.
        self::getClient($anon);
        $anon->request('GET', '/yonetim/bolum/ana-sayfa');
        self::assertResponseRedirects('/giris');
        $anon->request('GET', '/yonetim/bolum/ana-sayfa/gorunum');
        self::assertResponseRedirects('/giris');
        $anon->request('POST', '/yonetim/bolum/ana-sayfa');
        self::assertResponseRedirects('/giris');

        // Step 2: Two SuperAdmins open the management screen concurrently (both see version 0).
        $saOneClient = $this->browser();
        $this->submitLogin($saOneClient, $saOne->getEmail());
        $saOneClient->request('GET', '/yonetim');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#panel-sidebar a[href="/yonetim/bolum/ana-sayfa"]');
        self::assertSelectorTextContains('a.admin-mini-link[href="/yonetim/bolum/ana-sayfa"]', 'Çalışıyor');

        $saOneCrawler = $saOneClient->request('GET', '/yonetim/bolum/ana-sayfa');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex, nofollow');
        self::assertSelectorTextContains('[data-testid="home-sections-layout-state"]', 'Kod varsayılanı etkin');
        self::assertSelectorTextSame('[data-testid="home-sections-version"]', '0');
        self::assertSelectorTextContains('body', 'Üst menü ve hesap çubuğu');
        self::assertSelectorTextContains('body', 'Alt bilgi (Footer) ve yasal bağlantılar');
        self::assertSelectorTextContains('[data-testid="home-section-row-hero"]', 'Sabit ilk konum');
        self::assertSelectorTextContains('[data-testid="home-section-row-closing"]', 'Sabit son konum');

        // GET stays read-only: still 0 rows in DB, and preview GET stays read-only & no-store.
        $this->assertLayoutRowCount(0);
        $previewCrawler = $saOneClient->request('GET', '/yonetim/bolum/ana-sayfa/gorunum');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex, nofollow');
        self::assertSame(1, $previewCrawler->filter('h1')->count());
        self::assertSame(self::DEFAULT_SECTION_IDS, $this->sectionIds($previewCrawler));
        $this->assertLayoutRowCount(0);

        $saTwoClient = $this->browser();
        $this->submitLogin($saTwoClient, $saTwo->getEmail());
        $saTwoCrawler = $saTwoClient->request('GET', '/yonetim/bolum/ana-sayfa');
        self::assertResponseIsSuccessful();
        $saTwoCsrf = (string) $saTwoCrawler->filter('form.admin-home-sections-form input[name="_token"]')->attr('value');
        $saTwoVersion = (string) $saTwoCrawler->filter('form.admin-home-sections-form input[name="expected_version"]')->attr('value');
        self::assertSame('0', $saTwoVersion);

        $saOneCsrf = (string) $saOneCrawler->filter('form.admin-home-sections-form input[name="_token"]')->attr('value');
        $saOneVersion = (string) $saOneCrawler->filter('form.admin-home-sections-form input[name="expected_version"]')->attr('value');
        self::assertSame('0', $saOneVersion);

        // Missing or invalid CSRF is rejected with 403 and writes nothing.
        self::getClient($saOneClient);
        $saOneClient->request('POST', '/yonetim/bolum/ana-sayfa', [
            'expected_version' => '0',
            'order' => HomepageSectionCatalog::keys(),
            'visibility' => $this->defaultVisibilityMap(),
        ]);
        self::assertResponseStatusCodeSame(403);
        $this->assertLayoutRowCount(0);

        // Targeted server validations (unknown id, duplicate id, missing id, invalid visibility, fixed order/hide attempts) return 422 with zero partial writes.
        $baseVisibility = $this->defaultVisibilityMap();

        $invalidPayloads = [
            'unknown_id' => [
                'order' => ['hero', 'siniflar', 'seviyeler', 'vitrin', 'icerikler', 'ogretmenler', 'kurumlar', 'her-ekran', 'hacked-id', 'closing'],
                'visibility' => $baseVisibility,
            ],
            'duplicate_id' => [
                'order' => ['hero', 'siniflar', 'siniflar', 'vitrin', 'icerikler', 'ogretmenler', 'kurumlar', 'her-ekran', 'haberler', 'closing'],
                'visibility' => $baseVisibility,
            ],
            'missing_id' => [
                'order' => ['hero', 'siniflar', 'vitrin', 'icerikler', 'ogretmenler', 'kurumlar', 'her-ekran', 'haberler', 'closing'],
                'visibility' => $baseVisibility,
            ],
            'invalid_visibility' => [
                'order' => HomepageSectionCatalog::keys(),
                'visibility' => array_merge($baseVisibility, ['seviyeler' => 'gecersiz']),
            ],
            'missing_visibility' => [
                'order' => HomepageSectionCatalog::keys(),
                'visibility' => array_diff_key($baseVisibility, ['seviyeler' => true]),
            ],
            'move_hero_down' => [
                'order' => ['siniflar', 'hero', 'seviyeler', 'vitrin', 'icerikler', 'ogretmenler', 'kurumlar', 'her-ekran', 'haberler', 'closing'],
                'visibility' => $baseVisibility,
            ],
            'move_closing_up' => [
                'order' => ['hero', 'siniflar', 'seviyeler', 'vitrin', 'icerikler', 'ogretmenler', 'kurumlar', 'her-ekran', 'closing', 'haberler'],
                'visibility' => $baseVisibility,
            ],
            'hide_hero' => [
                'order' => HomepageSectionCatalog::keys(),
                'visibility' => array_merge($baseVisibility, ['hero' => '0']),
            ],
            'hide_mandatory_anchor_section_icerikler' => [
                'order' => HomepageSectionCatalog::keys(),
                'visibility' => array_merge($baseVisibility, ['icerikler' => '0']),
            ],
            'hide_mandatory_anchor_section_vitrin' => [
                'order' => HomepageSectionCatalog::keys(),
                'visibility' => array_merge($baseVisibility, ['vitrin' => '0']),
            ],
        ];

        foreach ($invalidPayloads as $case => $data) {
            self::getClient($saOneClient);
            $saOneClient->request('POST', '/yonetim/bolum/ana-sayfa', [
                '_token' => $saOneCsrf,
                'expected_version' => '0',
                'order' => $data['order'],
                'visibility' => $data['visibility'],
            ]);
            self::assertResponseStatusCodeSame(422, 'Expected 422 for case '.$case);
            $this->assertLayoutRowCount(0);
        }

        // SuperAdmin 1 saves a valid change: move 'haberler' before 'her-ekran' and hide 'seviyeler'.
        $reordered = ['hero', 'siniflar', 'vitrin', 'icerikler', 'ogretmenler', 'kurumlar', 'haberler', 'her-ekran', 'seviyeler', 'closing'];
        $updatedVisibility = array_merge($baseVisibility, ['seviyeler' => '0']);

        self::getClient($saOneClient);
        $saOneClient->request('POST', '/yonetim/bolum/ana-sayfa', [
            '_token' => $saOneCsrf,
            'expected_version' => '0',
            'order' => $reordered,
            'visibility' => $updatedVisibility,
        ]);
        self::assertResponseRedirects('/yonetim/bolum/ana-sayfa', 303);
        $saOneAfter = $saOneClient->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.admin-flash--success', 'Ana sayfa bölüm düzeni kaydedildi.');
        self::assertSelectorTextContains('[data-testid="home-sections-layout-state"]', 'Kaydedilmiş düzen etkin');
        self::assertSelectorTextSame('[data-testid="home-sections-version"]', '1');

        $this->assertLayoutRowCount(1);
        $this->assertAuditRecorded($saOne, 1, ['seviyeler'], 9);

        // Step 3: Separate anonymous browser context immediately sees the updated order and hidden section absent.
        $anonUpdated = $this->browser();
        $anonUpdatedCrawler = $anonUpdated->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('no-store', (string) $anonUpdated->getResponse()->headers->get('Cache-Control'));
        self::assertSame(
            ['siniflar', 'vitrin', 'icerikler', 'ogretmenler', 'kurumlar', 'haberler', 'her-ekran'],
            $this->sectionIds($anonUpdatedCrawler),
        );
        self::assertSame(0, $anonUpdatedCrawler->filter('#seviyeler')->count());
        self::assertSelectorExists('#haberler a[href="/blog"]');
        self::assertSelectorExists('#haberler a[href="/haberler"]');
        self::assertSelectorTextContains('#haberler', 'Ana Sayfa Kontrol Haberi');
        self::assertSelectorExists('#vitrin #soru-cevap a[href="/soru-cevap"]');
        self::assertSelectorExists('#siniflar a[href="/dersler/1"]');

        // Step 4: SuperAdmin 2 tries to save using their previously loaded stale form (expected_version = 0).
        // Must receive 409 Conflict with clear feedback and NOT overwrite SuperAdmin 1's layout!
        self::getClient($saTwoClient);
        $saTwoClient->request('POST', '/yonetim/bolum/ana-sayfa', [
            '_token' => $saTwoCsrf,
            'expected_version' => $saTwoVersion,
            'order' => HomepageSectionCatalog::keys(),
            'visibility' => array_merge($baseVisibility, ['haberler' => '0']),
        ]);
        self::assertResponseStatusCodeSame(409);
        self::assertSelectorTextContains('[data-testid="home-sections-error"]', 'güncellendi');
        self::assertSelectorTextSame('[data-testid="home-sections-version"]', '1');

        // Confirm anonymous homepage still reflects SuperAdmin 1's layout (not overwritten by stale form).
        self::getClient($anonUpdated);
        $anonStillUpdated = $anonUpdated->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSame(
            ['siniflar', 'vitrin', 'icerikler', 'ogretmenler', 'kurumlar', 'haberler', 'her-ekran'],
            $this->sectionIds($anonStillUpdated),
        );

        // Forward-compatibility & corrupt DB key defense on public GET /:
        // Inject an obsolete/unknown section key directly into persisted JSON and verify GET / stays 200 without 500 or dynamic template resolution.
        $this->injectUnknownStoredSectionKey();
        $anonResilientClient = $this->browser();
        $anonResilient = $anonResilientClient->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('artik-kaldirilmis-bolum', (string) $anonResilientClient->getResponse()->getContent());
        self::assertSame(
            ['siniflar', 'vitrin', 'icerikler', 'ogretmenler', 'kurumlar', 'haberler', 'her-ekran'],
            $this->sectionIds($anonResilient),
        );

        // Step 5: SuperAdmin reloads current layout and restores default order & visibility.
        self::getClient($saOneClient);
        $saReload = $saOneClient->request('GET', '/yonetim/bolum/ana-sayfa');
        self::assertResponseIsSuccessful();
        $restoreCsrf = (string) $saReload->filter('form.admin-home-sections-form input[name="_token"]')->attr('value');
        $restoreVersion = (string) $saReload->filter('form.admin-home-sections-form input[name="expected_version"]')->attr('value');
        self::assertSame('1', $restoreVersion);

        $saOneClient->request('POST', '/yonetim/bolum/ana-sayfa', [
            '_token' => $restoreCsrf,
            'expected_version' => $restoreVersion,
            'order' => HomepageSectionCatalog::keys(),
            'visibility' => $baseVisibility,
        ]);
        self::assertResponseRedirects('/yonetim/bolum/ana-sayfa', 303);
        $saOneClient->followRedirect();
        self::assertSelectorTextContains('.admin-flash--success', 'Ana sayfa bölüm düzeni kaydedildi.');
        self::assertSelectorTextSame('[data-testid="home-sections-version"]', '2');

        // Anonymous homepage returns cleanly to defaults with all CTAs & queries working.
        $anonRestored = $this->browser()->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSame(self::DEFAULT_SECTION_IDS, $this->sectionIds($anonRestored));
        self::assertSelectorExists('#seviyeler a[href="/dersler/1"]');
        self::assertSelectorExists('#siniflar a[href="/dersler/1"]');
        self::assertSelectorExists('#vitrin #soru-cevap a[href="/soru-cevap"]');
        self::assertSelectorExists('#haberler a[href="/blog"]');
        self::assertSelectorExists('#haberler a[href="/haberler"]');
        self::assertSelectorTextContains('#haberler', 'Ana Sayfa Kontrol Haberi');
    }

    /**
     * @return list<string>
     */
    private function sectionIds(Crawler $crawler): array
    {
        return $crawler->filter('section[id]')->each(
            static fn (Crawler $node): string => (string) $node->attr('id'),
        );
    }

    /**
     * @return array<string, string>
     */
    private function defaultVisibilityMap(): array
    {
        $map = [];
        foreach (HomepageSectionCatalog::all() as $definition) {
            $map[$definition->key] = $definition->defaultVisible ? '1' : '0';
        }

        return $map;
    }

    private function assertLayoutRowCount(int $expected): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var HomepageSectionLayoutRepository $repo */
        $repo = static::getContainer()->get(HomepageSectionLayoutRepository::class);
        $row = $repo->findDefault();
        if (0 === $expected) {
            self::assertNull($row);
        } else {
            self::assertInstanceOf(HomepageSectionLayout::class, $row);
        }
        self::ensureKernelShutdown();
    }

    /**
     * @param list<string> $expectedHidden
     */
    private function assertAuditRecorded(User $actor, int $expectedVersion, array $expectedHidden, int $expectedVisibleCount): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var SecurityAuditEventRepository $repo */
        $repo = static::getContainer()->get(SecurityAuditEventRepository::class);
        $events = $repo->findBy(['action' => SecurityAuditAction::HomepageSectionsUpdated], ['occurredAt' => 'DESC']);
        self::assertNotEmpty($events);
        $latest = $events[0];
        self::assertTrue($latest->getActorUser()?->getId()->equals($actor->getId()));
        $meta = $latest->getMetadata();
        self::assertSame($expectedVersion, $meta['version'] ?? null);
        self::assertSame($expectedHidden, $meta['hidden_section_keys'] ?? null);
        self::assertSame($expectedVisibleCount, $meta['visible_section_count'] ?? null);
        self::assertIsArray($meta['section_order'] ?? null);
        self::ensureKernelShutdown();
    }

    private function injectUnknownStoredSectionKey(): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        /** @var HomepageSectionLayoutRepository $repo */
        $repo = static::getContainer()->get(HomepageSectionLayoutRepository::class);
        $layout = $repo->findDefault();
        self::assertInstanceOf(HomepageSectionLayout::class, $layout);
        $config = $layout->getSectionsConfig();
        array_splice($config, 2, 0, [['key' => 'artik-kaldirilmis-bolum', 'visible' => true]]);
        $em->getConnection()->executeStatement(
            'UPDATE homepage_section_layouts SET sections_config = :cfg WHERE layout_key = :k',
            [
                'cfg' => json_encode($config, \JSON_THROW_ON_ERROR),
                'k' => HomepageSectionLayout::DEFAULT_KEY,
            ],
        );
        self::ensureKernelShutdown();
    }

    private function seedPublishedNewsAndCatalog(User $author, User $publisher): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $c = static::getContainer();

        /** @var NewsArticleManager $news */
        $news = $c->get(NewsArticleManager::class);
        $category = $news->createCategory($publisher, 'Ana Sayfa Kontrol Kategorisi');
        $article = $news->createDraft(
            $author,
            'Ana Sayfa Kontrol Haberi',
            'Ana sayfa haber bandi dogrulama ozeti.',
            'Ana sayfa haber bandi tam govde metni.',
            $category->getId(),
        );
        $news->submitForReview($author, $article);
        $news->publish($publisher, $article);

        /** @var CatalogWriteService $catalog */
        $catalog = $c->get(CatalogWriteService::class);
        $subject = $catalog->createSubject(GradeLevel::Grade1, 'Kontrol Matematik', null, 1, 'home-sec-mat');
        $catalog->publishSubject($subject->getId());
        $unit = $catalog->createUnit($subject->getId(), 'Sayilar', null, 1, 'home-sec-sayilar');
        $catalog->publishUnit($unit->getId());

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
            if ($schema->tablesExist(['homepage_section_layouts'])) {
                $conn->executeStatement('DELETE FROM homepage_section_layouts');
            }
            if ($schema->tablesExist(['news_articles'])) {
                $conn->executeStatement("DELETE FROM news_articles WHERE title = 'Ana Sayfa Kontrol Haberi'");
            }
            if ($schema->tablesExist(['news_categories'])) {
                $conn->executeStatement("DELETE FROM news_categories WHERE slug = 'ana-sayfa-kontrol-kategorisi'");
            }
            if ($schema->tablesExist(['catalog_units'])) {
                $conn->executeStatement("DELETE FROM catalog_units WHERE slug = 'home-sec-sayilar'");
            }
            if ($schema->tablesExist(['catalog_subjects'])) {
                $conn->executeStatement("DELETE FROM catalog_subjects WHERE slug = 'home-sec-mat'");
            }
            if ($schema->tablesExist(['security_audit_events'])) {
                $conn->executeStatement("DELETE FROM security_audit_events WHERE action = 'homepage_sections_updated'");
            }
            if ($schema->tablesExist(['users'])) {
                $conn->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'home_sec_%@example.com'");
            }
            if ($conn->isConnected()) {
                $conn->close();
            }
            self::ensureKernelShutdown();
        } catch (\Throwable) {
        }
    }
}
