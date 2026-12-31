<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Enum\UserRole;
use App\LearningContent\Document\BunnyStorageConfiguration;
use App\LearningContent\Document\R2Configuration;
use App\Tests\Support\PlatformSettingsTestSupport;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class AdminPlatformStorageHttpTest extends WebTestCase
{
    use PlatformSettingsTestSupport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanupPlatformSettings('platform_storage_%@example.com');
    }

    protected function tearDown(): void
    {
        $this->cleanupPlatformSettings('platform_storage_%@example.com');
        parent::tearDown();
    }

    public function testStorageTabHidesKeysAndRejectsIncompleteProvider(): void
    {
        $sa = $this->createUser('platform_storage_sa@example.com', UserRole::SuperAdmin);
        $client = $this->loggedInClient($sa);

        $crawler = $client->request('GET', '/yonetim/bolum/ayarlar?sekme=depolama');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Platform ayarları');
        self::assertSelectorExists('[data-testid="platform-storage-local"]');
        self::assertSelectorExists('[data-testid="platform-storage-bunny"][disabled]');
        self::assertSelectorExists('[data-testid="platform-storage-r2"][disabled]');
        self::assertSelectorTextContains('[data-testid="platform-storage-card"]', 'Kurulu');
        self::assertSelectorTextContains('[data-testid="platform-storage-card"]', 'Eksik');
        self::assertSelectorExists('[data-testid="platform-storage-files"]');
        self::assertSelectorExists('input[name="access_key"][value=""]');
        self::assertSelectorExists('input[name="secret_access_key"][value=""]');
        self::assertSame(0, $crawler->filter('form.aui-split__main form')->count());
        self::assertSelectorExists('#bunny-access-key[form="storage-credential-save-bunny"][value=""]');
        self::assertSelectorExists('[data-testid="platform-storage-bunny-save"][form="storage-credential-save-bunny"]');
        self::assertSelectorExists('[data-testid="platform-storage-bunny-save"]');
        self::assertSelectorTextContains('#storage-keys-heading', 'Anahtarlar neden burada yok?');
        self::assertSelectorTextContains('.aui-split__side', 'Şifre kaydedildikten sonra bir daha gösterilmez.');
        $html = (string) $client->getResponse()->getContent();
        $this->assertSecretsAbsent($html);
        $this->assertSecretInputsEmpty($html);

        $token = $crawler->filter('form.aui-split__main input[name="_token"]')->attr('value');
        self::assertIsString($token);
        $client->request('POST', '/yonetim/bolum/ayarlar', [
            '_token' => $token,
            'expected_version' => '0',
            'storage_submitted' => '1',
            'upload_storage_provider' => 'bunny',
            'banner_tone' => 'info',
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-testid="platform-settings-error"]', 'kurulu değil');
        self::assertSame(0, $this->settingsCount());
        // Per file type (31.12.2026): images and backups have their own choice.
        $crawler = $client->request('GET', '/yonetim/bolum/ayarlar?sekme=depolama');
        self::assertSelectorExists('[data-testid="platform-image_storage_provider"] option[value=""][selected]');
        self::assertSelectorExists('[data-testid="platform-image_storage_provider"] option[value="r2"][disabled]');
        self::assertSelectorTextContains('[data-testid="platform-backup_storage_provider"]', 'Otomatik (R2, yoksa Bunny)');
        $token = $crawler->filter('form.aui-split__main input[name="_token"]')->attr('value');
        self::assertIsString($token);
        $client->request('POST', '/yonetim/bolum/ayarlar', [
            '_token' => $token, 'expected_version' => '0', 'storage_submitted' => '1', 'banner_tone' => 'info',
            'upload_storage_provider' => 'local', 'image_storage_provider' => 'r2', 'backup_storage_provider' => '',
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->settingsCount());
        $client->request('POST', '/yonetim/bolum/ayarlar', [
            '_token' => $token, 'expected_version' => '0', 'storage_submitted' => '1', 'banner_tone' => 'info',
            'upload_storage_provider' => 'local', 'image_storage_provider' => '', 'backup_storage_provider' => 'local',
        ]);
        self::assertResponseRedirects();
        $choice = static::getContainer()->get(\App\PlatformSettings\UploadStorageProviderChoice::class);
        self::assertInstanceOf(\App\PlatformSettings\UploadStorageProviderChoice::class, $choice);
        self::assertSame('local', $choice->forBackups());
        self::assertSame('local', $choice->forQuestionImages());
        $selector = static::getContainer()->get(\App\Backup\OffsiteBackupStoreSelector::class);
        self::assertInstanceOf(\App\Backup\OffsiteBackupStoreSelector::class, $selector);
        self::assertNull($selector->select(), '"Yalnız sunucu" sends backups nowhere else.');
    }

    public function testConnectionTestRequiresSuperAdminAndCsrf(): void
    {
        $admin = $this->createUser('platform_storage_admin@example.com', UserRole::Admin);
        $adminClient = $this->loggedInClient($admin);
        $adminClient->request('POST', '/yonetim/bolum/ayarlar/depolama/test', [
            '_token' => 'invalid',
            'provider' => 'local',
        ]);
        self::assertResponseStatusCodeSame(403);

        $anon = $this->browser();
        $anon->request('POST', '/yonetim/bolum/ayarlar/depolama/test', ['provider' => 'local']);
        self::assertResponseRedirects('/giris');

        $sa = $this->createUser('platform_storage_csrf@example.com', UserRole::SuperAdmin);
        $client = $this->loggedInClient($sa);
        $client->request('POST', '/yonetim/bolum/ayarlar/depolama/test', ['provider' => 'local']);
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/yonetim/bolum/ayarlar/depolama/test', [
            '_token' => 'invalid',
            'provider' => 'local',
        ]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->probeCount());
    }

    public function testLocalProbeSucceedsAndFourthAttemptIsRateLimited(): void
    {
        $sa = $this->createUser('platform_storage_probe@example.com', UserRole::SuperAdmin);
        $client = $this->loggedInClient($sa);
        $token = $this->testToken($client);

        for ($attempt = 1; $attempt <= 3; ++$attempt) {
            $client->request('POST', '/yonetim/bolum/ayarlar/depolama/test', [
                '_token' => $token,
                'provider' => 'local',
            ]);
            self::assertResponseRedirects('/yonetim/bolum/ayarlar', null, 'attempt '.$attempt);
        }

        $client->followRedirect();
        self::assertSelectorTextContains('[data-testid="platform-storage-card"]', 'Son test:');
        self::assertSelectorTextContains('[data-testid="platform-storage-card"]', 'Çalışıyor');
        self::assertSame(1, $this->probeCount());
        self::assertGreaterThanOrEqual(1, $this->auditCount());
        $this->assertSecretsAbsent((string) $client->getResponse()->getContent());

        $client->request('POST', '/yonetim/bolum/ayarlar/depolama/test', [
            '_token' => $token,
            'provider' => 'local',
        ]);
        self::assertResponseStatusCodeSame(429);
        self::assertSelectorTextContains('[data-testid="platform-settings-error"]', 'en fazla 3');
    }

    private function testToken(KernelBrowser $client): string
    {
        $crawler = $client->request('GET', '/yonetim/bolum/ayarlar?sekme=depolama');
        $token = $crawler->filter('#platform-storage-test-local input[name="_token"]')->attr('value');
        self::assertIsString($token);
        self::assertNotSame('', $token);

        return $token;
    }

    private function assertSecretInputsEmpty(string $html): void
    {
        self::assertGreaterThan(0, preg_match_all('/<input\b[^>]*(?:name="(?:access_key|access_key_id|secret_access_key|current_password)")[^>]*>/', $html, $matches));
        self::assertNotSame([], $matches[0]);
        foreach ($matches[0] as $tag) {
            self::assertMatchesRegularExpression('/\bvalue=""/', $tag);
        }
    }

    private function assertSecretsAbsent(string $html): void
    {
        $bunny = static::getContainer()->get(BunnyStorageConfiguration::class);
        $r2 = static::getContainer()->get(R2Configuration::class);
        self::assertInstanceOf(BunnyStorageConfiguration::class, $bunny);
        self::assertInstanceOf(R2Configuration::class, $r2);
        foreach ($this->configuredSecrets($bunny, $r2) as $secret) {
            self::assertStringNotContainsString($secret, $html);
        }
    }

    /**
     * @return list<string>
     */
    private function configuredSecrets(BunnyStorageConfiguration $bunny, R2Configuration $r2): array
    {
        $secrets = [];
        foreach (['accessKey', 'secretAccessKey', 'secret'] as $property) {
            foreach ([$bunny, $r2] as $config) {
                if (!property_exists($config, $property)) {
                    continue;
                }
                $ref = new \ReflectionProperty($config, $property);
                $value = $ref->getValue($config);
                if (\is_string($value) && '' !== $value) {
                    $secrets[] = $value;
                }
            }
        }

        return $secrets;
    }

    private function settingsCount(): int
    {
        return (int) $this->platformConnection()->fetchOne('SELECT COUNT(*) FROM platform_settings');
    }

    private function probeCount(): int
    {
        return (int) $this->platformConnection()->fetchOne('SELECT COUNT(*) FROM storage_connection_probes');
    }

    private function auditCount(): int
    {
        return (int) $this->platformConnection()->fetchOne("SELECT COUNT(*) FROM security_audit_events WHERE action = 'storage_connection_tested'");
    }
}
