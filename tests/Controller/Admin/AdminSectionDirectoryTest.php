<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\UserRepository;
use App\Service\Admin\AdminSectionCatalog;
use App\Service\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class AdminSectionDirectoryTest extends WebTestCase
{
    public function testSuperAdminCanOpenEveryPlannedSection(): void
    {
        $client = $this->browser();
        $this->login($client, 'section_dir_sa@example.com', UserRole::SuperAdmin);
        $client->disableReboot();
        $client->request('GET', '/yonetim');
        self::assertResponseIsSuccessful();
        // Tabler T1 overview no longer duplicates the sidebar as "Bölümler" cards.
        self::assertSelectorNotExists('#admin-nav-shortcuts');
        self::assertSelectorNotExists('article.aui-section-card');
        self::assertSelectorExists('a[href="/yonetim/yol-haritasi"]');
        self::assertSelectorExists('[data-testid="admin-pending-work"]');
        self::assertSelectorExists('[data-testid="admin-integrations"]');
        self::assertSelectorTextContains('[data-testid="admin-integrations"]', 'Sistem durumu');
        self::assertSelectorTextContains('[data-testid="admin-integrations"]', 'Robot doğrulaması');
        self::assertSelectorExists('#panel-sidebar a[href="/yonetim/sorular"]');
        self::assertSelectorExists('#panel-sidebar a[href="/yonetim/bolum/odevler"]');
        self::assertSelectorExists('#panel-sidebar a[href="/yonetim/bolum/dokumanlar"]');
        self::assertSelectorExists('#panel-sidebar a[href="/yonetim/bolum/dokuman-kuyrugu"]');
        self::assertSelectorExists('#panel-sidebar a[href="/yonetim/bolum/videolar"]');
        self::assertSelectorExists('#panel-sidebar a[href="/yonetim/bolum/video-katalog"]');
        self::assertSelectorExists('#panel-sidebar a[href="/yonetim/kullanicilar"]');
        self::assertSelectorExists('#panel-sidebar a[href="/yonetim/ogretmenler"]');
        self::assertSelectorExists('#panel-sidebar a[href="/yonetim/rol-yetkileri"]');
        self::assertCount(0, $client->getCrawler()->filter('#panel-sidebar a[href="/yonetim/bolum/operasyon"]'));

        $client->request('GET', '/yonetim/yol-haritasi');
        self::assertResponseIsSuccessful();
        self::assertCount(\count(AdminSectionCatalog::all()), $client->getCrawler()->filter('.admin-roadmap-card'));

        foreach (AdminSectionCatalog::all() as $section) {
            $href = '/yonetim/bolum/'.$section['key'];
            $client->request('GET', $href);
            self::assertResponseIsSuccessful();
            self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
            self::assertSelectorTextContains('h1', $section['label']);
            self::assertSelectorTextContains('.admin-stage', 'Yakında');
            self::assertSelectorTextContains('body', 'Eksik işlemler');
            self::assertSelectorNotExists('button:contains("Kaydet")');
            self::assertSelectorNotExists('button:contains("Oluştur")');
        }

        // Promoted commerce screens left the planned catalog; old section keys must 404.
        $client->request('GET', '/yonetim/bolum/paketler');
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/yonetim/bolum/siparisler');
        self::assertResponseStatusCodeSame(404);
        self::assertNull(AdminSectionCatalog::find('paketler'));
        self::assertNull(AdminSectionCatalog::find('siparisler'));
        self::assertNotNull(AdminSectionCatalog::find('kuponlar'));

        $client->request('GET', '/yonetim/bolum/raporlar');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('h1', 'Raporlar');
        self::assertSelectorNotExists('.admin-stage');
        // Ready surface chrome (empty vs list body copy depends on shared fixture seed).
        self::assertSelectorExists('.admin-reports-page');
        self::assertSelectorTextContains('.admin-reports-page', 'Kurum testleri bu listede yer almaz');

        $client->request('GET', '/yonetim/bolum/odevler');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('h1', 'Ödev ve projeler');
        self::assertSelectorNotExists('.admin-stage');
        self::assertSelectorExists('[data-testid="admin-homework-overview"]');

        $client->request('GET', '/yonetim/bolum/medya');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('h1', 'Medya ve depolama');
        self::assertSelectorNotExists('.admin-stage');
        self::assertSelectorExists('.aui-media');
        self::assertSelectorTextContains('#media-list-heading', 'Medya kayıtları');

        $client->request('GET', '/yonetim/bolum/dokumanlar');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('h1', 'Dokümanlar');
        self::assertSelectorNotExists('.admin-stage');
        self::assertSelectorExists('.aui-docs');

        $client->request('GET', '/yonetim/bolum/dokuman-kuyrugu');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('h1', 'Doküman kuyruğu');
        self::assertSelectorNotExists('.admin-stage');

        $client->request('GET', '/yonetim/bolum/videolar');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('h1', 'Videolar');
        self::assertSelectorNotExists('.admin-stage');
        self::assertSelectorExists('.aui-videos');

        $client->request('GET', '/yonetim/bolum/video-katalog');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('h1', 'Video kataloğu');
        self::assertSelectorNotExists('.admin-stage');

        $client->request('GET', '/yonetim');
        self::assertResponseIsSuccessful();
        $simLink = $client->getCrawler()->filter('#panel-sidebar a[href="/yonetim/bolum/simulasyonlar"]');
        self::assertCount(1, $simLink);
        $client->request('GET', '/yonetim/bolum/simulasyonlar');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('h1', 'Simülasyonlar');
        self::assertSelectorNotExists('.admin-stage');
        self::assertSelectorExists('.aui-sim');
        self::assertSelectorExists('a[href="/yonetim/bolum/simulasyonlar/yeni"]');

        $client->request('GET', '/yonetim');
        self::assertResponseIsSuccessful();
        $qnaLink = $client->getCrawler()->filter('#panel-sidebar a[href="/yonetim/bolum/soru-cevap"]');
        self::assertCount(1, $qnaLink);
        $client->request('GET', '/yonetim/bolum/soru-cevap');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('h1', 'Soru-cevap');
        self::assertSelectorNotExists('.admin-stage');
        self::assertSelectorExists('.aui-qna');

        $client->request('GET', '/yonetim');
        self::assertResponseIsSuccessful();
        $homeSectionsLink = $client->getCrawler()->filter('#panel-sidebar a[href="/yonetim/bolum/ana-sayfa"]');
        self::assertCount(1, $homeSectionsLink);
        $client->request('GET', '/yonetim/bolum/ana-sayfa');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('h1', 'Ana sayfa bölümleri');
        self::assertSelectorNotExists('.admin-stage');
        self::assertSelectorExists('.aui-home-sections');

        $client->request('GET', '/yonetim');
        self::assertResponseIsSuccessful();
        $menuFooterLink = $client->getCrawler()->filter('#panel-sidebar a[href="/yonetim/bolum/menu-footer"]');
        self::assertCount(1, $menuFooterLink);
        $client->request('GET', '/yonetim/bolum/menu-footer');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('h1', 'Menü ve footer');
        self::assertSelectorNotExists('.admin-stage');
        self::assertSelectorExists('.aui-menu-footer');

        $client->request('GET', '/yonetim');
        self::assertResponseIsSuccessful();
        $pagesLink = $client->getCrawler()->filter('#panel-sidebar a[href="/yonetim/bolum/sayfalar"]');
        self::assertCount(1, $pagesLink);
        $client->request('GET', '/yonetim/bolum/sayfalar');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('h1', 'Sayfalar');
        self::assertSelectorNotExists('.admin-stage');
        self::assertSelectorExists('.aui-pages');
        self::assertSelectorExists('a[href="/yonetim/bolum/sayfalar/yeni"]');

        $client->request('GET', '/yonetim');
        self::assertResponseIsSuccessful();
        $seoLink = $client->getCrawler()->filter('#panel-sidebar a[href="/yonetim/bolum/seo"]');
        self::assertCount(1, $seoLink);
        $client->request('GET', '/yonetim/bolum/seo');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('h1', 'SEO');
        self::assertSelectorNotExists('.admin-stage');
        self::assertSelectorExists('.aui-seo');

        $client->request('GET', '/yonetim');
        self::assertResponseIsSuccessful();
        $contactLink = $client->getCrawler()->filter('#panel-sidebar a[href="/yonetim/bolum/iletisim"]');
        self::assertCount(1, $contactLink);
        $client->request('GET', '/yonetim/bolum/iletisim');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('h1', 'İletişim ve Destek');
        self::assertSelectorNotExists('.admin-stage');
        self::assertSelectorExists('.admin-contact-page');

        $client->request('GET', '/yonetim');
        self::assertResponseIsSuccessful();
        $supportLink = $client->getCrawler()->filter('#panel-sidebar a[href="/yonetim/bolum/destek"]');
        self::assertCount(1, $supportLink);
        self::assertStringContainsString('Destek talepleri', $supportLink->text());
        $client->request('GET', '/yonetim/bolum/destek');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('h1', 'Destek talepleri');
        self::assertSelectorNotExists('.admin-stage');
        self::assertSelectorExists('.admin-support-page');

        $client->request('GET', '/yonetim');
        self::assertResponseIsSuccessful();
        $notificationsLink = $client->getCrawler()->filter('#panel-sidebar a[href="/yonetim/bolum/bildirimler"]');
        self::assertCount(1, $notificationsLink);
        $client->request('GET', '/yonetim/bolum/bildirimler');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('h1', 'Bildirimler');
        self::assertSelectorExists('[data-testid="admin-notifications-overview"]');

        $client->request('GET', '/yonetim/bolum/ogretmenler');
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/yonetim/bolum/subeler');
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/yonetim/subeler');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Şube ve kampüsler');
        $client->request('GET', '/yonetim/ogretmenler');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Öğretmenler');
        $client->request('GET', '/yonetim/bolum/rol-izinleri');
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/yonetim/rol-yetkileri');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Rol ve modül izinleri');

        $client->request('GET', '/yonetim/bolum/yok');
        self::assertResponseStatusCodeSame(404);
    }

    public function testAdminCannotOpenPlannedSectionsAndKeepsWorkingLinks(): void
    {
        $client = $this->browser();
        $this->login($client, 'section_dir_admin@example.com', UserRole::Admin);
        $client->request('GET', '/yonetim');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[href="/yonetim/haberler"]');
        self::assertSelectorExists('a[href="/yonetim/blog"]');
        self::assertSelectorExists('a[href="/yonetim/kullanicilar"]');
        self::assertGreaterThan(0, $client->getCrawler()->filter('#panel-sidebar a[href="/yonetim/haberler"]')->count());
        self::assertGreaterThan(0, $client->getCrawler()->filter('#panel-sidebar a[href="/yonetim/blog"]')->count());
        self::assertSame(1, $client->getCrawler()->filter('#panel-sidebar a[href^="/yonetim/bolum/"]')->count());
        self::assertSelectorExists('#panel-sidebar a[href="/yonetim/bolum/dokuman-kuyrugu"]');
        self::assertSame(0, $client->getCrawler()->filter('#panel-sidebar a[href="/yonetim/odemeler"]')->count());
        self::assertGreaterThan(0, $client->getCrawler()->filter('#panel-sidebar a[href="/yonetim/kullanicilar"]')->count());
        self::assertGreaterThan(0, $client->getCrawler()->filter('#panel-sidebar a[href="/yonetim/ogretmenler"]')->count());
        self::assertSelectorNotExists('a[href="/yonetim/bolum/subeler"]');
        self::assertSelectorNotExists('a[href="/yonetim/subeler"]');
        self::assertSelectorNotExists('a[href="/yonetim/bolum/dokumanlar"]');
        self::assertSelectorNotExists('a[href="/yonetim/bolum/videolar"]');
        self::assertSelectorNotExists('a[href="/yonetim/bolum/video-katalog"]');
        self::assertSelectorNotExists('a[href="/yonetim/bolum/medya"]');
        self::assertSelectorNotExists('a[href="/yonetim/bolum/simulasyonlar"]');
        self::assertSelectorNotExists('a[href="/yonetim/bolum/soru-cevap"]');
        self::assertSelectorNotExists('a[href="/yonetim/bolum/ana-sayfa"]');
        self::assertSelectorNotExists('a[href="/yonetim/bolum/menu-footer"]');
        self::assertSelectorNotExists('a[href="/yonetim/bolum/sayfalar"]');
        self::assertSelectorNotExists('a[href="/yonetim/bolum/seo"]');
        self::assertSelectorNotExists('a[href="/yonetim/bolum/iletisim"]');
        self::assertSelectorNotExists('a[href="/yonetim/bolum/destek"]');
        self::assertSelectorNotExists('a[href="/yonetim/bolum/bildirimler"]');
        self::assertSelectorNotExists('a[href="/yonetim/bolum/raporlar"]');
        self::assertSelectorNotExists('a[href="/yonetim/bolum/odevler"]');
        self::assertSelectorNotExists('article.aui-section-card--media');
        self::assertSelectorNotExists('a[href="/yonetim/odemeler"]');
        self::assertSelectorNotExists('a[href="/yonetim/rol-yetkileri"]');
        $client->request('GET', '/yonetim/bolum/odevler');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/yonetim/bolum/raporlar');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/yonetim/bolum/dokumanlar');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/yonetim/bolum/videolar');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/yonetim/bolum/video-katalog');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/yonetim/bolum/medya');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/yonetim/bolum/simulasyonlar');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/yonetim/bolum/simulasyonlar/yeni');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/yonetim/bolum/soru-cevap');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/yonetim/bolum/ana-sayfa');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/yonetim/bolum/ana-sayfa/gorunum');
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/yonetim/bolum/ana-sayfa');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/yonetim/bolum/menu-footer');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/yonetim/bolum/menu-footer/gorunum');
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/yonetim/bolum/menu-footer');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/yonetim/bolum/sayfalar');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/yonetim/bolum/sayfalar/yeni');
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/yonetim/bolum/sayfalar');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/yonetim/bolum/seo');
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/yonetim/bolum/seo');
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/yonetim/bolum/seo/sifirla');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/yonetim/bolum/iletisim');
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/yonetim/bolum/iletisim');
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/yonetim/bolum/iletisim/sifirla');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/yonetim/bolum/destek');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/yonetim/bolum/bildirimler');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/yonetim/ogretmenler');
        self::assertResponseIsSuccessful();
        $client->request('GET', '/yonetim/rol-yetkileri');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/yonetim/bolum/ogretmenler');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/yonetim/bolum/subeler');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/yonetim/subeler');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/yonetim/haberler');
        self::assertResponseIsSuccessful();
        $client->request('GET', '/yonetim/blog');
        self::assertResponseIsSuccessful();
        $client->request('GET', '/yonetim/bolum/dokuman-kuyrugu');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('h1', 'Doküman kuyruğu');
    }

    public function testActiveAdminGroupStaysOpen(): void
    {
        $client = $this->browser();
        $this->login($client, 'section_dir_current@example.com', UserRole::Admin);
        $client->request('GET', '/yonetim/sorular');
        self::assertResponseIsSuccessful();
        self::assertSame('true', $client->getCrawler()->filter('#nav-group-learning .panel-nav-group__toggle')->attr('aria-expanded'));
        self::assertSame('false', $client->getCrawler()->filter('#nav-group-campus .panel-nav-group__toggle')->attr('aria-expanded'));
        self::assertSelectorExists('#nav-group-learning a[href="/yonetim/sorular"][aria-current="page"]');
        self::assertSelectorNotExists('#nav-group-overview.is-open');
    }

    public function testTeacherWorkspaceAndAnonymousStayOutsidePlannedSections(): void
    {
        $teacher = $this->browser();
        $this->login($teacher, 'section_dir_teacher@example.com', UserRole::Teacher);
        $teacher->request('GET', '/yonetim/bolum/simulasyonlar');
        self::assertResponseStatusCodeSame(403);
        $teacher->request('GET', '/yonetim/bolum/ana-sayfa');
        self::assertResponseStatusCodeSame(403);
        $teacher->request('GET', '/yonetim/bolum/menu-footer');
        self::assertResponseStatusCodeSame(403);
        $teacher->request('GET', '/yonetim/bolum/sayfalar');
        self::assertResponseStatusCodeSame(403);
        $teacher->request('GET', '/yonetim/bolum/seo');
        self::assertResponseStatusCodeSame(403);
        $teacher->request('GET', '/yonetim/bolum/iletisim');
        self::assertResponseStatusCodeSame(403);
        $teacher->request('GET', '/yonetim/bolum/destek');
        self::assertResponseStatusCodeSame(403);
        $teacher->request('GET', '/yonetim/bolum/bildirimler');
        self::assertResponseStatusCodeSame(403);
        $teacher->request('GET', '/yonetim/bolum/dokuman-kuyrugu');
        self::assertResponseStatusCodeSame(403);
        $teacher->request('GET', '/yonetim/bolum/video-katalog');
        self::assertResponseStatusCodeSame(403);
        $teacher->request('GET', '/yonetim/bolum/odevler');
        self::assertResponseStatusCodeSame(403);
        $teacher->request('GET', '/yonetim/ogretmenler');
        self::assertResponseStatusCodeSame(403);
        $teacher->request('GET', '/yonetim/rol-yetkileri');
        self::assertResponseStatusCodeSame(403);
        $teacher->request('GET', '/calisma-alani');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#teacher-sidebar');
        self::assertSelectorExists('a[href="/yonetim/icerikler"]');
        self::assertSelectorNotExists('#nav-group-media');
        self::assertSelectorNotExists('a[href="/yonetim/bolum/simulasyonlar"]');

        $anon = $this->browser();
        $anon->request('GET', '/yonetim/bolum/simulasyonlar');
        self::assertResponseRedirects('/giris');
        $anon->request('GET', '/yonetim/bolum/ana-sayfa');
        self::assertResponseRedirects('/giris');
        $anon->request('GET', '/yonetim/bolum/menu-footer');
        self::assertResponseRedirects('/giris');
        $anon->request('GET', '/yonetim/bolum/sayfalar');
        self::assertResponseRedirects('/giris');
        $anon->request('GET', '/yonetim/bolum/seo');
        self::assertResponseRedirects('/giris');
        $anon->request('GET', '/yonetim/bolum/iletisim');
        self::assertResponseRedirects('/giris');
        $anon->request('GET', '/yonetim/bolum/destek');
        self::assertResponseRedirects('/giris');
        $anon->request('GET', '/yonetim/bolum/bildirimler');
        self::assertResponseRedirects('/giris');
        $anon->request('GET', '/yonetim/bolum/odevler');
        self::assertResponseRedirects('/giris');
        $anon->request('GET', '/yonetim/rol-yetkileri');
        self::assertResponseRedirects('/giris');
    }

    private function browser(): KernelBrowser
    {
        self::ensureKernelShutdown();

        return static::createClient();
    }

    private function login(KernelBrowser $client, string $email, UserRole $role): void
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
        $this->closeDatabase();
        self::ensureKernelShutdown();

        $crawler = $client->request('GET', '/giris');
        $client->submit($crawler->selectButton('Giriş yap')->form([
            '_username' => $email,
            '_password' => 'Guclu-Parola-123!',
        ]));
        $client->followRedirect();
    }

    private function closeDatabase(): void
    {
        if (!static::$booted) {
            return;
        }
        $em = static::getContainer()->get(EntityManagerInterface::class);
        if ($em instanceof EntityManagerInterface && $em->getConnection()->isConnected()) {
            $em->getConnection()->close();
        }
    }

    protected function tearDown(): void
    {
        $this->closeDatabase();
        try {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            if ($em->getConnection()->createSchemaManager()->tablesExist(['users'])) {
                $em->getConnection()->executeStatement(
                    "DELETE FROM users WHERE normalized_email LIKE 'section_dir_%@example.com'",
                );
            }
            $this->closeDatabase();
        } catch (\Throwable) {
        }
        parent::tearDown();
    }
}
