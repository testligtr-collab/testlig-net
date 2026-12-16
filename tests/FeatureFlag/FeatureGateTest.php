<?php

declare(strict_types=1);

namespace App\Tests\FeatureFlag;

use App\Enum\UserRole;
use App\FeatureFlag\FeatureFlag;
use App\Tests\Support\PlatformSettingsTestSupport;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class FeatureGateTest extends WebTestCase
{
    use PlatformSettingsTestSupport;

    private const EMAIL_LIKE = 'ffgate_%@example.com';

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanupPlatformSettings(self::EMAIL_LIKE);
    }

    protected function tearDown(): void
    {
        $this->cleanupPlatformSettings(self::EMAIL_LIKE);
        parent::tearDown();
    }

    public function testEverythingIsOpenWithoutARecordAndWithAnAllOnRecord(): void
    {
        foreach ([null, array_fill_keys(FeatureFlag::keys(), true)] as $flags) {
            if (null !== $flags) {
                $this->seedSettingsRow(['feature_flags' => $flags]);
            }
            $client = $this->browser();
            foreach (['/kayit', '/kayit/ogrenci', '/soru-cevap', '/haberler', '/blog'] as $path) {
                $client->request('GET', $path);
                self::assertResponseStatusCodeSame(200, $path);
                self::assertSelectorNotExists('[data-feature-disabled]', $path);
            }
        }
    }

    public function testRegistrationClosedShowsTheInfoPageAndRefusesPosts(): void
    {
        $this->seedSettingsRow(['feature_flags' => ['registration' => false]]);
        $client = $this->browser();

        foreach (['/kayit', '/kayit/ogrenci', '/kayit/veli', '/kayit/ogretmen', '/kayit/kurum'] as $path) {
            $client->request('GET', $path);
            self::assertResponseStatusCodeSame(200, $path);
            self::assertSelectorTextContains('h1', 'Yeni kayıtlar geçici olarak kapalı');
            self::assertSelectorNotExists('form[name="registration_form"]', $path);
            self::assertSelectorNotExists('input[type="password"]', $path);
            self::assertStringContainsString('noindex', (string) $client->getResponse()->headers->get('X-Robots-Tag'));
            self::assertSelectorExists('meta[name="robots"][content="noindex"]');
        }

        $client->request('POST', '/kayit/ogrenci', ['registration_form' => ['email' => 'ffgate_closed@example.com']]);
        self::assertResponseStatusCodeSame(403);
        self::assertSelectorTextContains('h1', 'Yeni kayıtlar geçici olarak kapalı');
        self::assertSame(0, (int) $this->platformConnection()->fetchOne("SELECT COUNT(*) FROM users WHERE normalized_email = 'ffgate_closed@example.com'"));
    }

    public function testRegistrationClosedKeepsOutOfScopeRoutesWorking(): void
    {
        $this->seedSettingsRow(['feature_flags' => ['registration' => false]]);
        $client = $this->browser();

        foreach (['/kayit/eposta-kontrol', '/kayit/dogrulama-yeniden', '/giris', '/sifremi-unuttum'] as $path) {
            $client->request('GET', $path);
            self::assertNotSame(403, $client->getResponse()->getStatusCode(), $path);
            self::assertNotSame(404, $client->getResponse()->getStatusCode(), $path);
            self::assertSelectorNotExists('[data-feature-disabled]', $path);
        }
    }

    public function testApplicationsClosedShowTheInfoPage(): void
    {
        $this->createUser('ffgate_applicant@example.com', UserRole::Student);
        $this->seedSettingsRow(['feature_flags' => ['teacher_application' => false, 'institution_application' => false]]);
        $user = $this->findUser('ffgate_applicant@example.com');
        $client = $this->loggedInClient($user);

        $client->request('GET', '/basvuru/ogretmen');
        self::assertResponseStatusCodeSame(200);
        self::assertSelectorTextContains('h1', 'Öğretmen başvuruları geçici olarak kapalı');
        self::assertSelectorNotExists('main form');

        $client->request('POST', '/basvuru/ogretmen');
        self::assertResponseStatusCodeSame(403);

        $client->request('GET', '/basvuru/kurum');
        self::assertResponseStatusCodeSame(200);
        self::assertSelectorTextContains('h1', 'Kurum başvuruları geçici olarak kapalı');

        $client->request('POST', '/basvuru/kurum');
        self::assertResponseStatusCodeSame(403);
    }

    public function testEachApplicationFlagOnlyClosesItsOwnPage(): void
    {
        $this->createUser('ffgate_applicant2@example.com', UserRole::Student);
        $this->seedSettingsRow(['feature_flags' => ['teacher_application' => false]]);
        $client = $this->loggedInClient($this->findUser('ffgate_applicant2@example.com'));

        $client->request('GET', '/basvuru/ogretmen');
        self::assertSelectorExists('[data-feature-disabled]');
        $client->request('GET', '/basvuru/kurum');
        self::assertSelectorNotExists('[data-feature-disabled]');
        self::assertResponseStatusCodeSame(200);
    }

    public function testPublicQnaAndNewsClosedAnswerWith404(): void
    {
        $this->seedSettingsRow(['feature_flags' => ['public_qna' => false, 'news' => false]]);
        $client = $this->browser();

        foreach (['/soru-cevap', '/soru-cevap/ornek-soru', '/haberler', '/haberler/ornek-haber', '/blog', '/blog/ornek-yazi'] as $path) {
            $client->request('GET', $path);
            self::assertResponseStatusCodeSame(404, $path);
        }

        // The other modules stay open.
        $client->request('GET', '/kayit');
        self::assertResponseStatusCodeSame(200);
        self::assertSelectorNotExists('[data-feature-disabled]');
    }

    public function testNewsClosedDoesNotCloseQnaAndTheReverse(): void
    {
        $this->seedSettingsRow(['feature_flags' => ['news' => false]]);
        $client = $this->browser();
        $client->request('GET', '/soru-cevap');
        self::assertResponseStatusCodeSame(200);
        $client->request('GET', '/haberler');
        self::assertResponseStatusCodeSame(404);

        $this->seedSettingsRow(['feature_flags' => ['public_qna' => false]]);
        $client = $this->browser();
        $client->request('GET', '/haberler');
        self::assertResponseStatusCodeSame(200);
        $client->request('GET', '/soru-cevap');
        self::assertResponseStatusCodeSame(404);
    }

    public function testAdminScreensAreNotAffectedByAnyFlag(): void
    {
        $this->seedSettingsRow(['feature_flags' => array_fill_keys(FeatureFlag::keys(), false)]);
        $this->createUser('ffgate_sa@example.com', UserRole::SuperAdmin);
        $client = $this->loggedInClient($this->findUser('ffgate_sa@example.com'));

        foreach (['/yonetim', '/yonetim/bolum/ayarlar', '/yonetim/haberler', '/yonetim/blog'] as $path) {
            $client->request('GET', $path);
            self::assertResponseStatusCodeSame(200, $path);
        }
    }

    public function testNewsClosedHidesItsLinksAndTheSitemapEntry(): void
    {
        $client = $this->browser();
        $client->request('GET', '/');
        self::assertSelectorExists('a[href="/haberler"]');
        $client->request('GET', '/sitemap.xml');
        self::assertStringContainsString('/blog', (string) $client->getResponse()->getContent());

        $this->seedSettingsRow(['feature_flags' => ['news' => false]]);
        $client = $this->browser();
        foreach (['/', '/giris', '/kayit', '/dersler'] as $path) {
            $client->request('GET', $path);
            self::assertResponseStatusCodeSame(200, $path);
            self::assertSelectorNotExists('a[href="/haberler"]', $path);
            self::assertSelectorNotExists('a[href^="/haberler/"]', $path);
            self::assertSelectorNotExists('a[href="/blog"]', $path);
        }

        $client->request('GET', '/sitemap.xml');
        self::assertResponseStatusCodeSame(200);
        $sitemap = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString('/blog', $sitemap);
        self::assertStringNotContainsString('/haberler', $sitemap);
        self::assertStringContainsString('/dersler', $sitemap);
    }

    public function testRegistrationClosedHidesTheRegisterLinksEverywhere(): void
    {
        $client = $this->browser();
        $client->request('GET', '/giris');
        self::assertSelectorExists('a[href="/kayit"]');

        $this->seedSettingsRow(['feature_flags' => ['registration' => false]]);
        $client = $this->browser();
        foreach (['/', '/giris', '/dersler', '/gizlilik', '/haberler'] as $path) {
            $client->request('GET', $path);
            self::assertResponseStatusCodeSame(200, $path);
            self::assertSelectorNotExists('a[href="/kayit"], a[href^="/kayit/ogrenci"], a[href^="/kayit/veli"], a[href^="/kayit/ogretmen"], a[href^="/kayit/kurum"]', $path);
        }
        // Login itself stays fully usable, and half-finished sign-ups can still resend the verification mail.
        $client->request('GET', '/giris');
        self::assertSelectorExists('form input[name="_username"]');
        self::assertSelectorExists('a[href="/kayit/dogrulama-yeniden"]');
    }

    public function testQnaClosedTurnsTheHomepageCardIntoASoonCard(): void
    {
        $client = $this->browser();
        $client->request('GET', '/');
        self::assertSelectorExists('a[href="/soru-cevap"]');

        $this->seedSettingsRow(['feature_flags' => ['public_qna' => false]]);
        $client = $this->browser();
        $client->request('GET', '/');
        self::assertResponseStatusCodeSame(200);
        self::assertSelectorNotExists('a[href^="/soru-cevap"]');
        self::assertSelectorExists('#soru-cevap.hp-vcard--soon');
    }

    private function findUser(string $email): \App\Entity\User
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var \App\Repository\UserRepository $users */
        $users = static::getContainer()->get(\App\Repository\UserRepository::class);
        $user = $users->findOneBy(['normalizedEmail' => mb_strtolower($email)]);
        self::assertInstanceOf(\App\Entity\User::class, $user);
        self::ensureKernelShutdown();

        return $user;
    }
}
