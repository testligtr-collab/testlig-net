<?php

declare(strict_types=1);

namespace App\Tests\EventSubscriber;

use App\Entity\PlatformSettings;
use App\Enum\UserRole;
use App\Tests\Support\PlatformSettingsTestSupport;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class MaintenanceModeTest extends WebTestCase
{
    use PlatformSettingsTestSupport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanupPlatformSettings('maint_%@example.com');
    }

    protected function tearDown(): void
    {
        $this->cleanupPlatformSettings('maint_%@example.com');
        parent::tearDown();
    }

    public function testSiteIsNormalWhileMaintenanceIsOffOrRowIsMissing(): void
    {
        $client = $this->browser();
        $client->request('GET', '/');
        self::assertResponseStatusCodeSame(200);

        $this->seedSettingsRow(['maintenance_enabled' => 0, 'maintenance_message' => 'Kapalı mesaj']);
        $client = $this->browser();
        $client->request('GET', '/');
        self::assertResponseStatusCodeSame(200);
        self::assertStringNotContainsString('Kapalı mesaj', (string) $client->getResponse()->getContent());
    }

    public function testAnonymousVisitorsGet503WithRetryAfterAndNoindexWhileExemptPathsStayOpen(): void
    {
        $this->seedSettingsRow(['maintenance_enabled' => 1, 'maintenance_message' => 'Veritabanı yükseltmesi sürüyor.', 'version' => 2]);

        $client = $this->browser();
        $client->request('GET', '/');
        self::assertResponseStatusCodeSame(503);
        self::assertResponseHeaderSame('Retry-After', '600');
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex, nofollow');
        self::assertSelectorTextContains('[data-testid="maintenance-message"]', 'Veritabanı yükseltmesi sürüyor.');
        self::assertSelectorExists('meta[name="robots"][content="noindex, nofollow"]');
        self::assertSelectorNotExists('#main-content');
        self::assertSelectorNotExists('.public-header');

        foreach (['/kayit', '/iletisim', '/sayfalar/yok-boyle-bir-sayfa'] as $path) {
            $client->request('GET', $path);
            self::assertResponseStatusCodeSame(503, $path);
        }

        $client->request('GET', '/giris');
        self::assertResponseStatusCodeSame(200);
        $client->request('GET', '/health');
        self::assertNotSame(503, $client->getResponse()->getStatusCode());
        $client->request('GET', '/yonetim');
        self::assertNotSame(503, $client->getResponse()->getStatusCode());
        self::assertResponseRedirects('/giris');
        $client->request('GET', '/robots.txt');
        self::assertNotSame(503, $client->getResponse()->getStatusCode());
        $client->request('GET', '/images/yok-boyle-bir-dosya.png');
        self::assertNotSame(503, $client->getResponse()->getStatusCode());
        $client->request('POST', '/cikis');
        self::assertNotSame(503, $client->getResponse()->getStatusCode());
    }

    public function testPaymentWebhookIsNotBlockedByMaintenance(): void
    {
        $this->seedSettingsRow(['maintenance_enabled' => 1, 'maintenance_message' => 'Webhook muafiyet testi.']);

        $client = $this->browser();
        $client->request('POST', '/webhook/odeme/iyzico', [], [], ['CONTENT_TYPE' => 'application/json'], '{}');

        // Whatever the webhook ingress answers (signature rejection, unknown provider, ...), it must not be
        // the maintenance page.
        self::assertNotSame(503, $client->getResponse()->getStatusCode());
        self::assertSelectorNotExists('[data-testid="maintenance-message"]');
        self::assertFalse($client->getResponse()->headers->has('Retry-After'));
        self::assertStringNotContainsString('Webhook muafiyet testi.', (string) $client->getResponse()->getContent());
    }

    public function testBlankMessageFallsBackToTheDefault(): void
    {
        $this->seedSettingsRow(['maintenance_enabled' => 1, 'maintenance_message' => '   ']);
        $client = $this->browser();
        $client->request('GET', '/');
        self::assertResponseStatusCodeSame(503);
        self::assertSelectorTextContains('[data-testid="maintenance-message"]', PlatformSettings::DEFAULT_MAINTENANCE_MESSAGE);
    }

    public function testSuperAdminSeesTheWholeSiteWithAWarningStripButOthersAreBlocked(): void
    {
        $sa = $this->createUser('maint_sa@example.com', UserRole::SuperAdmin);
        $admin = $this->createUser('maint_admin@example.com', UserRole::Admin);
        $student = $this->createUser('maint_student@example.com', UserRole::Student);
        $this->seedSettingsRow(['maintenance_enabled' => 1, 'maintenance_message' => 'Bakım sürüyor.']);

        $saClient = $this->loggedInClient($sa);
        $saClient->request('GET', '/');
        self::assertResponseStatusCodeSame(200);
        self::assertSelectorTextContains('[data-testid="platform-maintenance-strip"]', 'Bakım modu açık');
        $saClient->request('GET', '/yonetim');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="platform-maintenance-strip"]');

        $adminClient = $this->loggedInClient($admin);
        $adminClient->request('GET', '/');
        self::assertResponseStatusCodeSame(503);
        $adminClient->request('GET', '/yonetim');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-testid="platform-maintenance-strip"]');

        $studentClient = $this->loggedInClient($student);
        $studentClient->request('GET', '/');
        self::assertResponseStatusCodeSame(503);
        $studentClient->request('GET', '/ogrenci');
        self::assertResponseStatusCodeSame(503);
    }

    public function testDeletingTheRowReopensTheSite(): void
    {
        $this->seedSettingsRow(['maintenance_enabled' => 1]);
        $client = $this->browser();
        $client->request('GET', '/');
        self::assertResponseStatusCodeSame(503);

        $this->platformConnection()->executeStatement('DELETE FROM platform_settings');
        $this->invalidatePlatformCache();
        $client = $this->browser();
        $client->request('GET', '/');
        self::assertResponseStatusCodeSame(200);
    }

    public function testCachedMaintenanceFlagIsUsedWithoutAnotherDatabaseRead(): void
    {
        $this->seedSettingsRow(['maintenance_enabled' => 1]);
        $client = $this->browser();
        $client->request('GET', '/');
        self::assertResponseStatusCodeSame(503);

        // Row removed behind the cache's back: the 30 second cache still answers 503 until invalidated.
        $this->platformConnection()->executeStatement('DELETE FROM platform_settings');
        $client = $this->browser();
        $client->request('GET', '/');
        self::assertResponseStatusCodeSame(503);

        $this->invalidatePlatformCache();
        $client = $this->browser();
        $client->request('GET', '/');
        self::assertResponseStatusCodeSame(200);
    }
}
