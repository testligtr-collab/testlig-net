<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Enum\UserRole;
use App\LearningContent\Document\BunnyStorageConfiguration;
use App\LearningContent\Document\LearningDocumentStoreResolver;
use App\Storage\StorageCredentialCipher;
use App\Storage\StorageCredentialSource;
use App\Tests\Support\PlatformSettingsTestSupport;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class AdminStorageCredentialHttpTest extends WebTestCase
{
    use PlatformSettingsTestSupport;

    private const PASSWORD = 'Guclu-Parola-123!';
    private const CANARY = 'canary-storage-secret-ab12';

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanupPlatformSettings('platform_cred_%@example.com');
    }

    protected function tearDown(): void
    {
        $this->cleanupPlatformSettings('platform_cred_%@example.com');
        parent::tearDown();
    }

    public function testCanarySecretNeverLeavesWriteOnlyStorage(): void
    {
        $sa = $this->createUser('platform_cred_canary@example.com', UserRole::SuperAdmin);
        $client = $this->credentialClient($sa, true);
        $token = $this->saveToken($client);

        $client->request('POST', '/yonetim/bolum/ayarlar/depolama/bilgi', $this->bunnyPayload($token, self::CANARY));
        self::assertResponseRedirects('/yonetim/bolum/ayarlar');

        $client->followRedirect();
        $html = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString(self::CANARY, $html);
        self::assertSelectorTextContains('[data-testid="platform-storage-bunny-access-saved"]', '••••ab12');
        self::assertSelectorExists('[data-testid="platform-storage-bunny-access"][value=""]');

        $row = $this->platformConnection()->fetchAssociative(
            "SELECT encrypted_value, last4 FROM storage_credential WHERE provider = 'bunny' AND field_name = 'access_key'",
        );
        self::assertIsArray($row);
        self::assertStringNotContainsString(self::CANARY, (string) $row['encrypted_value']);
        self::assertSame('ab12', $row['last4']);

        $metadata = (string) $this->platformConnection()->fetchOne(
            "SELECT metadata FROM security_audit_events WHERE action = 'storage_credentials_changed' ORDER BY occurred_at DESC LIMIT 1",
        );
        self::assertStringNotContainsString(self::CANARY, $metadata);
        self::assertStringContainsString('ab12', $metadata);
        self::assertStringContainsString('bunny', $metadata);

        $log = $this->logContents();
        self::assertStringNotContainsString(self::CANARY, $log);

        $bunny = static::getContainer()->get(BunnyStorageConfiguration::class);
        self::assertInstanceOf(BunnyStorageConfiguration::class, $bunny);
        self::assertTrue($bunny->isReady());
        self::assertSame(self::CANARY, $bunny->accessKey());
    }

    public function testWrongPasswordSavesNothingAndRateLimitStopsFurtherAttempts(): void
    {
        $sa = $this->createUser('platform_cred_rate@example.com', UserRole::SuperAdmin);
        $client = $this->credentialClient($sa, true);
        $token = $this->saveToken($client);

        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            $client->request('POST', '/yonetim/bolum/ayarlar/depolama/bilgi', $this->bunnyPayload($token, self::CANARY, 'yanlis-parola'));
            self::assertResponseStatusCodeSame(422, 'attempt '.$attempt);
            self::assertSame(0, $this->credentialCount());
        }

        $client->request('POST', '/yonetim/bolum/ayarlar/depolama/bilgi', $this->bunnyPayload($token, self::CANARY, 'yanlis-parola'));
        self::assertResponseStatusCodeSame(429);
        self::assertSame(0, $this->credentialCount());
        self::assertStringNotContainsString(self::CANARY, (string) $client->getResponse()->getContent());
    }

    public function testFailedConnectionProbeSavesNothing(): void
    {
        $sa = $this->createUser('platform_cred_fail@example.com', UserRole::SuperAdmin);
        $client = $this->credentialClient($sa, false);
        $token = $this->saveToken($client);

        $client->request('POST', '/yonetim/bolum/ayarlar/depolama/bilgi', $this->bunnyPayload($token, self::CANARY));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-testid="platform-settings-error"]', 'Bağlantı kurulamadı, bilgileri kontrol et');
        self::assertStringNotContainsString(self::CANARY, (string) $client->getResponse()->getContent());
        self::assertSame(0, $this->credentialCount());
    }

    public function testStoredValueWinsAndMissingRecordUsesEnvironment(): void
    {
        $bunny = null;
        self::bootKernel();
        $before = static::getContainer()->get(BunnyStorageConfiguration::class);
        self::assertInstanceOf(BunnyStorageConfiguration::class, $before);
        self::assertFalse($before->isReady());
        self::ensureKernelShutdown();

        $sa = $this->createUser('platform_cred_priority@example.com', UserRole::SuperAdmin);
        $client = $this->credentialClient($sa, true);
        $token = $this->saveToken($client);
        $client->request('POST', '/yonetim/bolum/ayarlar/depolama/bilgi', $this->bunnyPayload($token, self::CANARY));
        self::assertResponseRedirects('/yonetim/bolum/ayarlar');

        self::ensureKernelShutdown();
        self::bootKernel();
        $bunny = static::getContainer()->get(BunnyStorageConfiguration::class);
        self::assertInstanceOf(BunnyStorageConfiguration::class, $bunny);
        self::assertSame('panel-zone', $bunny->zone());
        self::assertSame(self::CANARY, $bunny->accessKey());
        self::ensureKernelShutdown();

        $this->platformConnection()->executeStatement('DELETE FROM storage_credential');
        $this->invalidateCredentialCache();
        self::ensureKernelShutdown();
        self::bootKernel();
        $after = static::getContainer()->get(BunnyStorageConfiguration::class);
        self::assertInstanceOf(BunnyStorageConfiguration::class, $after);
        self::assertFalse($after->isReady());
    }

    public function testUndecryptableRecordAsksForReentryAndDoesNotFallBackToLocal(): void
    {
        $sa = $this->createUser('platform_cred_reentry@example.com', UserRole::SuperAdmin);
        $foreign = new StorageCredentialCipher('different-app-secret-not-the-kernel');
        $now = '2026-12-17 12:20:00';
        $conn = $this->platformConnection();
        foreach (['zone' => 'panel-zone', 'access_key' => self::CANARY] as $field => $value) {
            $conn->insert('storage_credential', [
                'provider' => 'bunny',
                'field_name' => $field,
                'encrypted_value' => $foreign->encrypt($value),
                'last4' => 'access_key' === $field ? 'ab12' : null,
                'version' => 1,
                'updated_at' => $now,
            ]);
        }
        $this->invalidateCredentialCache();
        $this->seedSettingsRow(['upload_storage_provider' => 'bunny']);

        $client = $this->loggedInClient($sa);
        $client->request('GET', '/yonetim/bolum/ayarlar?sekme=depolama');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="platform-storage-reentry-bunny"]', 'Yeniden girilmesi gerekiyor');
        self::assertStringNotContainsString(self::CANARY, (string) $client->getResponse()->getContent());

        self::ensureKernelShutdown();
        self::bootKernel();
        $bunny = static::getContainer()->get(BunnyStorageConfiguration::class);
        self::assertInstanceOf(BunnyStorageConfiguration::class, $bunny);
        self::assertFalse($bunny->isReady());
        $resolver = static::getContainer()->get(LearningDocumentStoreResolver::class);
        self::assertInstanceOf(LearningDocumentStoreResolver::class, $resolver);
        try {
            $resolver->forUpload();
            self::fail('Unreadable Bunny credentials must not fall back to local storage.');
        } catch (\App\Exception\LearningContentException $exception) {
            self::assertSame('Bunny yapılandırması eksik.', $exception->getMessage());
        }
    }

    public function testRemovingSelectedProviderIsRefused(): void
    {
        $sa = $this->createUser('platform_cred_remove@example.com', UserRole::SuperAdmin);
        $client = $this->credentialClient($sa, true);
        $token = $this->saveToken($client);
        $client->request('POST', '/yonetim/bolum/ayarlar/depolama/bilgi', $this->bunnyPayload($token, self::CANARY));
        self::assertResponseRedirects('/yonetim/bolum/ayarlar');
        $this->seedSettingsRow(['upload_storage_provider' => 'bunny']);

        $removeToken = $this->removeToken($client);
        $client->request('POST', '/yonetim/bolum/ayarlar/depolama/bilgi/kaldir', [
            '_token' => $removeToken,
            'provider' => 'bunny',
            'current_password' => self::PASSWORD,
            'confirm_remove' => '1',
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-testid="platform-settings-error"]', 'Önce başka bir depolama seç');
        self::assertGreaterThan(0, $this->credentialCount());
    }

    public function testPermissionMatrixAndCsrf(): void
    {
        $admin = $this->createUser('platform_cred_admin@example.com', UserRole::Admin);
        $moderator = $this->createUser('platform_cred_mod@example.com', UserRole::Moderator);
        foreach ([$admin, $moderator] as $user) {
            $client = $this->loggedInClient($user);
            $client->request('POST', '/yonetim/bolum/ayarlar/depolama/bilgi', [
                '_token' => 'x',
                'provider' => 'bunny',
            ]);
            self::assertResponseStatusCodeSame(403);
        }

        $anon = $this->browser();
        $anon->request('POST', '/yonetim/bolum/ayarlar/depolama/bilgi', ['provider' => 'bunny']);
        self::assertResponseRedirects('/giris');

        $sa = $this->createUser('platform_cred_csrf@example.com', UserRole::SuperAdmin);
        $client = $this->loggedInClient($sa);
        $client->request('POST', '/yonetim/bolum/ayarlar/depolama/bilgi', ['provider' => 'bunny']);
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/yonetim/bolum/ayarlar/depolama/bilgi', [
            '_token' => 'invalid',
            'provider' => 'bunny',
            'current_password' => self::PASSWORD,
        ]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->credentialCount());
    }

    public function testMigrationMovesForwardAndBack(): void
    {
        self::ensureKernelShutdown();
        try {
            $this->runMigration('DoctrineMigrations\\Version20261217120000');
            self::ensureKernelShutdown();
            self::assertFalse($this->platformConnection()->createSchemaManager()->tablesExist(['storage_credential']));
            $this->runMigration('latest');
            self::ensureKernelShutdown();
            self::assertTrue($this->platformConnection()->createSchemaManager()->tablesExist(['storage_credential']));
        } finally {
            $this->runMigration('latest');
        }
    }

    private function runMigration(string $version): void
    {
        $command = [
            \PHP_BINARY,
            'bin/console',
            'doctrine:migrations:migrate',
            $version,
            '--no-interaction',
            '--env=test',
        ];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, \dirname(__DIR__, 3));
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
        self::assertSame(0, $status, trim((string) $stdout."\n".(string) $stderr));
    }

    private function credentialClient(\App\Entity\User $user, bool $probeOk): KernelBrowser
    {
        $client = $this->loggedInClient($user);
        $client->disableReboot();
        $stored = '';
        $client->getContainer()->set('http_client', new MockHttpClient(
            static function (string $method, string $url, array $options) use (&$stored, $probeOk): MockResponse {
                if (!$probeOk) {
                    return new MockResponse('provider-body-must-not-leak', ['http_code' => 401]);
                }
                if ('PUT' === $method) {
                    $stored = \is_string($options['body'] ?? null) ? $options['body'] : '';

                    return new MockResponse('', ['http_code' => 201]);
                }
                if ('GET' === $method) {
                    return new MockResponse($stored, [
                        'http_code' => 200,
                        'response_headers' => ['content-length' => (string) \strlen($stored)],
                    ]);
                }

                return new MockResponse('', ['http_code' => 200]);
            },
        ));

        return $client;
    }

    /**
     * @return array<string, string>
     */
    private function bunnyPayload(string $token, string $secret, string $password = self::PASSWORD): array
    {
        return [
            '_token' => $token,
            'provider' => 'bunny',
            'zone' => 'panel-zone',
            'access_key' => $secret,
            'current_password' => $password,
        ];
    }

    private function saveToken(KernelBrowser $client): string
    {
        $crawler = $client->request('GET', '/yonetim/bolum/ayarlar?sekme=depolama');
        $token = $crawler->filter('[data-testid="platform-storage-credentials-bunny"] input[name="_token"]')->attr('value');
        self::assertIsString($token);

        return $token;
    }

    private function removeToken(KernelBrowser $client): string
    {
        $crawler = $client->request('GET', '/yonetim/bolum/ayarlar?sekme=depolama');
        $token = $crawler->filter('[data-testid="platform-storage-bunny-remove"]')->ancestors()->filter('input[name="_token"]')->attr('value');
        if (!\is_string($token) || '' === $token) {
            $token = $crawler->filter('form[action="/yonetim/bolum/ayarlar/depolama/bilgi/kaldir"] input[name="_token"]')->attr('value');
        }
        self::assertIsString($token);

        return $token;
    }

    private function credentialCount(): int
    {
        return (int) $this->platformConnection()->fetchOne('SELECT COUNT(*) FROM storage_credential');
    }

    private function invalidateCredentialCache(): void
    {
        $cache = static::getContainer()->get('cache.app');
        if ($cache instanceof \Symfony\Contracts\Cache\CacheInterface) {
            $cache->delete(StorageCredentialSource::CACHE_KEY);
        }
        $source = static::getContainer()->get(StorageCredentialSource::class);
        if ($source instanceof StorageCredentialSource) {
            $source->invalidate();
        }
    }

    private function logContents(): string
    {
        $logsDir = static::getContainer()->getParameter('kernel.logs_dir');
        if (!\is_string($logsDir)) {
            return '';
        }
        $path = $logsDir.'/test.log';
        if (!is_file($path)) {
            return '';
        }

        return (string) file_get_contents($path);
    }
}
