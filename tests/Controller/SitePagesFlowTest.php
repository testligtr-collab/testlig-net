<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\UserRepository;
use App\Service\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class SitePagesFlowTest extends WebTestCase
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

    public function testAuthorizationGateNavAndPublicNotFound(): void
    {
        $anon = $this->browser();
        $anon->request('GET', '/yonetim/bolum/sayfalar');
        self::assertResponseRedirects('/giris');
        $anon->request('GET', '/yonetim/bolum/sayfalar/yeni');
        self::assertResponseRedirects('/giris');
        $anon->request('POST', '/yonetim/bolum/sayfalar', ['title' => 'Anonim Deneme']);
        self::assertResponseRedirects('/giris');

        $anon->request('GET', '/sayfalar/olmayan-sayfa');
        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertResponseHeaderSame('Pragma', 'no-cache');
        self::assertStringContainsString('noindex', (string) $anon->getResponse()->headers->get('x-robots-tag'));
        $anon->request('GET', '/sayfalar');
        self::assertResponseStatusCodeSame(404);

        foreach ([
            '/gizlilik' => 'Gizlilik ve Kişisel Verilerin Korunması',
            '/kullanim-kosullari' => 'Kullanım Koşulları',
            '/cerez-politikasi' => 'Çerez Politikası',
            '/cocuk-ve-veli-bilgilendirmesi' => 'Çocuklar ve Veliler İçin Bilgilendirme',
        ] as $path => $title) {
            $anon->request('GET', $path);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('h1', $title);
        }

        foreach ([
            ['page_flow_admin@example.com', UserRole::Admin],
            ['page_flow_moderator@example.com', UserRole::Moderator],
            ['page_flow_teacher@example.com', UserRole::Teacher],
            ['page_flow_student@example.com', UserRole::Student],
        ] as [$email, $role]) {
            $denied = $this->browser();
            $this->loginAs($denied, $email, $role);
            $denied->request('GET', '/yonetim/bolum/sayfalar');
            self::assertResponseStatusCodeSame(403);
            $denied->request('GET', '/yonetim/bolum/sayfalar/yeni');
            self::assertResponseStatusCodeSame(403);
            $denied->request('POST', '/yonetim/bolum/sayfalar', ['title' => 'Yetkisiz Sayfa Denemesi']);
            self::assertResponseStatusCodeSame(403);
        }

        $admin = $this->browser();
        $this->submitLogin($admin, 'page_flow_admin@example.com');
        $admin->request('GET', '/yonetim');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('a[href="/yonetim/bolum/sayfalar"]');

        $teacher = $this->browser();
        $this->submitLogin($teacher, 'page_flow_teacher@example.com');
        $teacher->request('GET', '/calisma-alani');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('a[href="/yonetim/bolum/sayfalar"]');

        $sa = $this->browser();
        $this->loginAs($sa, 'page_flow_sa@example.com', UserRole::SuperAdmin);
        $sa->request('GET', '/yonetim');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.panel-nav-group--site a[href="/yonetim/bolum/sayfalar"]');
        $sa->request('GET', '/yonetim/bolum/sayfalar');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('h1', 'Sayfalar');
        self::assertSelectorTextContains('body', 'Henüz sayfa yok');
    }

    public function testFiveStepLifecycleSlugCsrfConflictSitemapAndAudit(): void
    {
        $this->createPrivilegedUser('page_flow_sa@example.com', UserRole::SuperAdmin);
        $this->createPrivilegedUser('page_flow_admin@example.com', UserRole::Admin);

        // Step 1: SuperAdmin goes Site Yönetimi -> Sayfalar and creates a draft with an explicit slug.
        $sa = $this->browser();
        $this->submitLogin($sa, 'page_flow_sa@example.com');
        $sa->request('GET', '/yonetim/bolum/sayfalar/yeni');
        self::assertResponseIsSuccessful();
        $sa->submit($sa->getCrawler()->selectButton('Taslağı kaydet')->form([
            'title' => 'CANARY_PAGE_TITLE_31 Sentetik Bilgilendirme',
            'slug' => 'sentetik-sayfa',
            'summary' => 'Sentetik sayfa için kısa bilgilendirme özeti.',
            'body' => "İlk paragraf: bu sayfa sentetik içerikle hazırlanmıştır.\n\nİkinci paragraf: CANARY_PAGE_BODY_55 ziyaretçi metni burada yer alır.",
        ]));
        self::assertResponseStatusCodeSame(303);
        $sa->followRedirect();
        self::assertSelectorTextContains('[data-testid="page-status-badge"]', 'Taslak');
        self::assertSelectorTextContains('body', '/sayfalar/sentetik-sayfa');
        $adminShowPath = (string) parse_url((string) $sa->getRequest()->getUri(), \PHP_URL_PATH);
        $id = basename($adminShowPath);
        self::assertMatchesRegularExpression('/^[0-9a-f-]+$/', $id);

        // HTML in the body is rejected with 422 and nothing is created.
        $sa->request('GET', '/yonetim/bolum/sayfalar/yeni');
        $sa->submit($sa->getCrawler()->selectButton('Taslağı kaydet')->form([
            'title' => 'Geçersiz HTML Denemesi',
            'slug' => 'gecersiz-html',
            'summary' => 'Normal özet metni burada yer alır.',
            'body' => 'Bu gövde <script>alert(1)</script> içerdiği için reddedilir.',
        ]));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[role="alert"]', 'HTML etiketi veya < > karakteri içeremez.');

        // Conflicting slug is a clear form error; the existing page is untouched.
        $sa->request('GET', '/yonetim/bolum/sayfalar/yeni');
        $sa->submit($sa->getCrawler()->selectButton('Taslağı kaydet')->form([
            'title' => 'Çakışan Adres Denemesi',
            'slug' => 'sentetik-sayfa',
            'summary' => 'Aynı adres ikinci kez kullanılamaz.',
            'body' => 'Çakışan adres sunucu tarafında reddedilmelidir.',
        ]));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[role="alert"]', 'başka bir sayfada kullanılıyor');

        // Malformed slug and reserved legal slug are rejected.
        $sa->request('GET', '/yonetim/bolum/sayfalar/yeni');
        $sa->submit($sa->getCrawler()->selectButton('Taslağı kaydet')->form([
            'title' => 'Bozuk Adres Denemesi',
            'slug' => 'Geçersiz Adres!',
            'summary' => 'Bozuk adres biçimi reddedilmelidir.',
            'body' => 'Adres yalnızca küçük harf, rakam ve tire içerebilir.',
        ]));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[role="alert"]', 'yalnızca küçük harf, rakam ve tire');

        $sa->request('GET', '/yonetim/bolum/sayfalar/yeni');
        $sa->submit($sa->getCrawler()->selectButton('Taslağı kaydet')->form([
            'title' => 'Yasal Adres Gölgeleme Denemesi',
            'slug' => 'gizlilik',
            'summary' => 'Ayrılmış adres kullanılamaz.',
            'body' => 'Yasal sayfa adresi yönetilen sayfayla gölgelenemez.',
        ]));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[role="alert"]', 'ayrılmış bir adrestir');

        // Step 2: Authorized preview shows the visitor rendering; anonymous cannot reach it or the draft URL.
        $sa->request('GET', $adminShowPath.'/gorunum');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertStringContainsString('noindex', (string) $sa->getResponse()->headers->get('x-robots-tag'));
        self::assertSelectorTextContains('[data-testid="public-page-detail"]', 'CANARY_PAGE_TITLE_31');
        self::assertSelectorTextContains('[data-testid="public-page-body"]', 'CANARY_PAGE_BODY_55');

        $anon = $this->browser();
        $anon->request('GET', $adminShowPath.'/gorunum');
        self::assertResponseRedirects('/giris');
        $anon->request('GET', '/sayfalar/sentetik-sayfa');
        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        $anon->request('GET', '/sitemap.xml');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('/sayfalar/sentetik-sayfa', (string) $anon->getResponse()->getContent());

        // Missing CSRF on publish is rejected with 403 and the draft stays unpublished.
        self::getClient($sa);
        $sa->request('POST', $adminShowPath.'/yayimla', [
            'expected_version' => '0',
            'expected_status' => 'draft',
        ]);
        self::assertResponseStatusCodeSame(403);

        // A normal Admin cannot publish even with a token harvested from the SA form.
        $sa->request('GET', $adminShowPath);
        $publishToken = $sa->getCrawler()->filter('#page-publish-token')->attr('value');
        self::assertIsString($publishToken);
        $admin = $this->browser();
        $this->submitLogin($admin, 'page_flow_admin@example.com');
        $admin->request('POST', $adminShowPath.'/yayimla', [
            '_token' => $publishToken,
            'expected_version' => '0',
            'expected_status' => 'draft',
        ]);
        self::assertResponseStatusCodeSame(403);

        // Step 3: Publish, then the anonymous visitor opens the exact URL shown in admin.
        self::getClient($sa);
        $sa->submit($sa->getCrawler()->selectButton('Yayımla')->form());
        self::assertResponseStatusCodeSame(303);
        $sa->followRedirect();
        self::assertSelectorTextContains('[data-testid="page-status-badge"]', 'Yayında');
        self::assertSelectorTextContains('[data-testid="page-edit-locked-note"]', 'önce yayından kaldırın');
        self::assertSelectorExists('a[href="/sayfalar/sentetik-sayfa"]');

        // Published pages cannot be edited directly.
        $sa->request('GET', $adminShowPath.'/duzenle');
        self::assertResponseStatusCodeSame(404);

        // A second publish attempt with the (reusable) form token is an invalid transition.
        $sa->request('POST', $adminShowPath.'/yayimla', [
            '_token' => $publishToken,
            'expected_version' => '1',
            'expected_status' => 'published',
        ]);
        self::assertResponseStatusCodeSame(422);

        self::getClient($anon);
        $anon->request('GET', '/sayfalar/sentetik-sayfa');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertNull($anon->getResponse()->headers->get('x-robots-tag'));
        self::assertSelectorTextContains('h1', 'CANARY_PAGE_TITLE_31 Sentetik Bilgilendirme');
        self::assertSelectorTextContains('[data-testid="public-page-detail"]', 'Sentetik sayfa için kısa bilgilendirme özeti.');
        self::assertSelectorTextContains('[data-testid="public-page-body"]', 'İlk paragraf: bu sayfa sentetik içerikle hazırlanmıştır.');
        self::assertSelectorTextContains('[data-testid="public-page-body"]', 'CANARY_PAGE_BODY_55');

        $anon->request('GET', '/sitemap.xml');
        self::assertStringContainsString('/sayfalar/sentetik-sayfa', (string) $anon->getResponse()->getContent());

        // Legal pages are unaffected and cannot be shadowed.
        $anon->request('GET', '/gizlilik');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Gizlilik ve Kişisel Verilerin Korunması');

        // Admin list filters: published filter finds it, draft filter does not, invalid filter 404s.
        self::getClient($sa);
        $sa->request('GET', '/yonetim/bolum/sayfalar?durum=yayinda');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'CANARY_PAGE_TITLE_31');
        $sa->request('GET', '/yonetim/bolum/sayfalar?durum=taslak');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('CANARY_PAGE_TITLE_31', (string) $sa->getResponse()->getContent());
        $sa->request('GET', '/yonetim/bolum/sayfalar?durum=gecersiz');
        self::assertResponseStatusCodeSame(404);

        // Step 5: Unpublish closes the public URL and the sitemap entry; edit keeps the slug locked.
        $sa->request('GET', $adminShowPath);
        $sa->submit($sa->getCrawler()->selectButton('Yayından kaldır')->form());
        self::assertResponseStatusCodeSame(303);
        $sa->followRedirect();
        self::assertSelectorTextContains('[data-testid="page-status-badge"]', 'Yayından kaldırıldı');

        self::getClient($anon);
        $anon->request('GET', '/sayfalar/sentetik-sayfa');
        self::assertResponseStatusCodeSame(404);
        $anon->request('GET', '/sitemap.xml');
        self::assertStringNotContainsString('/sayfalar/sentetik-sayfa', (string) $anon->getResponse()->getContent());

        self::getClient($sa);
        $sa->request('GET', $adminShowPath.'/duzenle');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="slug"][disabled]');
        $staleForm = $sa->getCrawler()->selectButton('Değişiklikleri kaydet')->form();
        $sa->submit($sa->getCrawler()->selectButton('Değişiklikleri kaydet')->form([
            'title' => 'Güncellenmiş Sentetik Sayfa Başlığı',
            'summary' => 'Güncellenen kısa özet metni burada yer alır.',
            'body' => 'Güncellenmiş gövde metni aynı adreste yeniden yayımlanır.',
        ]));
        self::assertResponseStatusCodeSame(303);
        $sa->followRedirect();
        self::assertSelectorTextContains('h1', 'Güncellenmiş Sentetik Sayfa Başlığı');
        self::assertSelectorTextContains('body', '/sayfalar/sentetik-sayfa');

        // Stale form (old version/status) is rejected with 409 and never overwrites newer data.
        $staleForm->setValues([
            'title' => 'Eski Form Üzerine Yazmamalı',
            'summary' => 'Eski form sürümü reddedilmelidir.',
            'body' => 'Eski sürüm numarası 409 çatışma dönmelidir.',
        ]);
        $sa->submit($staleForm);
        self::assertResponseStatusCodeSame(409);
        $sa->request('GET', $adminShowPath);
        self::assertSelectorTextContains('h1', 'Güncellenmiş Sentetik Sayfa Başlığı');

        // Republish: the same URL serves the updated content again.
        $sa->submit($sa->getCrawler()->selectButton('Yayımla')->form());
        self::assertResponseStatusCodeSame(303);
        $sa->followRedirect();
        self::assertSelectorTextContains('[data-testid="page-status-badge"]', 'Yayında');

        self::getClient($anon);
        $anon->request('GET', '/sayfalar/sentetik-sayfa');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Güncellenmiş Sentetik Sayfa Başlığı');
        self::assertSelectorTextContains('[data-testid="public-page-body"]', 'Güncellenmiş gövde metni aynı adreste yeniden yayımlanır.');
        $anon->request('GET', '/sitemap.xml');
        self::assertStringContainsString('/sayfalar/sentetik-sayfa', (string) $anon->getResponse()->getContent());

        $this->assertAuditTrailIsPrivate();
    }

    private function assertAuditTrailIsPrivate(): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $rows = $em->getConnection()->fetchAllAssociative(
            "SELECT action, metadata FROM security_audit_events WHERE action LIKE 'site_page\\_%' ORDER BY occurred_at ASC",
        );
        self::assertGreaterThanOrEqual(5, \count($rows));
        $actions = array_column($rows, 'action');
        foreach (['site_page_created', 'site_page_updated', 'site_page_published', 'site_page_unpublished'] as $expected) {
            self::assertContains($expected, $actions);
        }
        $encoded = (string) json_encode(array_column($rows, 'metadata'));
        self::assertStringContainsString('site_page_id', $encoded);
        self::assertStringNotContainsString('CANARY_PAGE_BODY_55', $encoded);
        self::assertStringNotContainsString('CANARY_PAGE_TITLE_31', $encoded);
        self::assertStringNotContainsString('page_flow_sa@example.com', $encoded);
        self::ensureKernelShutdown();
    }

    private function browser(): KernelBrowser
    {
        self::ensureKernelShutdown();

        return static::createClient();
    }

    private function loginAs(KernelBrowser $client, string $email, UserRole $role): void
    {
        $this->createPrivilegedUser($email, $role);
        $this->submitLogin($client, $email);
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
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        \App\Tests\Support\SchoolListFixtures::completeTeacher($em, $user);
        self::ensureKernelShutdown();
    }

    public function testSuperAdminReplacesALegalTextWithoutChangingItsAddress(): void
    {
        $this->createPrivilegedUser('page_flow_legal@example.com', UserRole::SuperAdmin);
        $sa = $this->browser();
        $this->submitLogin($sa, 'page_flow_legal@example.com');

        $sa->request('GET', '/icerik-lisans-kosullari');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'İçerik Lisans Koşulları');

        $sa->request('GET', '/yonetim/bolum/sayfalar');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="legal-texts"]', 'Kullanım Koşulları');

        $sa->request('GET', '/yonetim/bolum/sayfalar/yeni?hukuki=nope');
        self::assertResponseStatusCodeSame(404);

        $crawler = $sa->request('GET', '/yonetim/bolum/sayfalar/yeni?hukuki=kullanim-kosullari');
        self::assertResponseIsSuccessful();
        $form = $crawler->selectButton('Taslağı kaydet')->form();
        $values = $form->getValues();
        self::assertSame('hukuk-kullanim-kosullari', $values['slug'] ?? null);
        self::assertIsString($values['body'] ?? null);
        self::assertStringContainsString('Hesap ve roller', $values['body']);

        $sa->submit($form, ['body' => "Hesap ve roller\n\nCANARY_LEGAL_BODY_77 avukat tarafından yazılan metin."]);
        self::assertResponseStatusCodeSame(303);
        $sa->followRedirect();
        $sa->submit($sa->getCrawler()->selectButton('Yayımla')->form());
        self::assertResponseStatusCodeSame(303);

        $sa->request('GET', '/kullanim-kosullari');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'CANARY_LEGAL_BODY_77');
        self::assertSelectorTextNotContains('body', 'Davet ekranı doğum tarihi');

        $sa->request('GET', '/sayfalar/hukuk-kullanim-kosullari');
        self::assertResponseStatusCodeSame(301);
        self::assertResponseRedirects('/kullanim-kosullari');

        $sa->request('GET', '/gizlilik');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextNotContains('body', 'CANARY_LEGAL_BODY_77');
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
                $conn->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'page_flow_%@example.com'");
            }
            self::ensureKernelShutdown();
        } catch (\Throwable) {
        }
    }
}
