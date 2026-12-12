<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Enum\UserRole;
use App\Tests\Support\PlatformSettingsTestSupport;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class PlatformBannerTest extends WebTestCase
{
    use PlatformSettingsTestSupport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanupPlatformSettings('banner_%@example.com');
    }

    protected function tearDown(): void
    {
        $this->cleanupPlatformSettings('banner_%@example.com');
        parent::tearDown();
    }

    public function testActiveBannerIsAnAccessibleRegionOnPublicPagesAndPanelsButNotInTheAdminShell(): void
    {
        $sa = $this->createUser('banner_sa@example.com', UserRole::SuperAdmin);
        $student = $this->createUser('banner_student@example.com', UserRole::Student);
        $this->seedSettingsRow([
            'banner_enabled' => 1,
            'banner_text' => 'Yarın 02:00 civarı kısa kesinti olabilir.',
            'banner_tone' => 'warning',
            'banner_starts_at' => '2020-01-01 00:00:00',
            'banner_ends_at' => '2099-01-01 00:00:00',
        ]);

        $anon = $this->browser();
        $anon->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('div[role="region"][aria-label="Duyuru"].platform-banner--warning');
        self::assertSelectorTextContains('[data-testid="platform-banner"]', 'Yarın 02:00 civarı kısa kesinti olabilir.');
        self::assertSelectorExists('[data-testid="platform-banner"] button[aria-label="Duyuruyu kapat"]');
        $dismissKey = (string) $anon->getCrawler()->filter('[data-testid="platform-banner"]')->attr('data-platform-banner-key-value');
        self::assertMatchesRegularExpression('/^testlig\.banner\.[0-9a-f]{12}$/', $dismissKey);
        $anon->request('GET', '/giris');
        self::assertSelectorExists('[data-testid="platform-banner"]');

        $studentClient = $this->loggedInClient($student);
        $studentClient->request('GET', '/ogrenci/kurulum');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="platform-banner"]');

        $saClient = $this->loggedInClient($sa);
        $saClient->request('GET', '/yonetim');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-testid="platform-banner"]');
        $saClient->request('GET', '/yonetim/bolum/ayarlar');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-testid="platform-banner"]');
        self::assertSelectorExists('[data-testid="platform-banner-preview"]');
    }

    public function testBannerIsHiddenOutsideItsWindowOrWhenDisabled(): void
    {
        foreach ([
            'before the window' => ['banner_enabled' => 1, 'banner_starts_at' => '2098-01-01 00:00:00', 'banner_ends_at' => null],
            'after the window' => ['banner_enabled' => 1, 'banner_starts_at' => null, 'banner_ends_at' => '2020-01-01 00:00:00'],
            'disabled' => ['banner_enabled' => 0, 'banner_starts_at' => null, 'banner_ends_at' => null],
        ] as $label => $window) {
            $this->seedSettingsRow($window + ['banner_text' => 'Görünmemeli', 'banner_tone' => 'info']);
            $client = $this->browser();
            $client->request('GET', '/');
            self::assertResponseIsSuccessful($label);
            self::assertSelectorNotExists('[data-testid="platform-banner"]', $label);
            self::assertStringNotContainsString('Görünmemeli', (string) $client->getResponse()->getContent(), $label);
        }

        $this->seedSettingsRow(['banner_enabled' => 1, 'banner_text' => 'Açık duyuru', 'banner_tone' => 'success', 'banner_starts_at' => '2020-01-01 00:00:00']);
        $client = $this->browser();
        $client->request('GET', '/');
        self::assertSelectorTextContains('[data-testid="platform-banner"]', 'Açık duyuru');
        self::assertSelectorExists('.platform-banner--success');
    }

    public function testLinkAppearsOnlyForAPublishedPageAndDisappearsWhenItIsUnpublished(): void
    {
        $sa = $this->createUser('banner_sa_link@example.com', UserRole::SuperAdmin);
        $page = $this->createSitePage($sa, 'ps-duyuru-detay', true);
        $this->seedSettingsRow([
            'banner_enabled' => 1,
            'banner_text' => 'Ayrıntılar için sayfaya bakın.',
            'banner_tone' => 'info',
            'banner_link_page_id' => $page->getId()->toRfc4122(),
        ]);

        $client = $this->browser();
        $client->request('GET', '/');
        self::assertSelectorExists('[data-testid="platform-banner"] a.platform-banner__link[href="/sayfalar/ps-duyuru-detay"]');

        $this->platformConnection()->executeStatement("UPDATE site_pages SET status = 'unpublished' WHERE slug = 'ps-duyuru-detay'");
        $client = $this->browser();
        $client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="platform-banner"]', 'Ayrıntılar için sayfaya bakın.');
        self::assertSelectorNotExists('[data-testid="platform-banner"] a.platform-banner__link');
    }
}
