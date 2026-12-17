<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Enum\UserRole;
use App\Tests\Support\PlatformSettingsTestSupport;
use App\Turnstile\TurnstileHttpClient;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class AdminTurnstileSettingsHttpTest extends WebTestCase
{
    use PlatformSettingsTestSupport;

    private const PASSWORD = 'Guclu-Parola-123!';
    private const CANARY = 'canary-turnstile-secret-ab12';

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanupPlatformSettings('turnstile_admin_%@example.com');
    }

    protected function tearDown(): void
    {
        TurnstileHttpClient::override(null);
        $this->cleanupPlatformSettings('turnstile_admin_%@example.com');
        parent::tearDown();
    }

    public function testCanarySecretNeverLeavesWriteOnlyStorage(): void
    {
        $client = $this->adminClient($this->createUser('turnstile_admin_canary@example.com', UserRole::SuperAdmin), true);
        $token = $this->saveToken($client);
        $client->request('POST', '/yonetim/bolum/ayarlar/guvenlik/anahtar', $this->payload($token));
        self::assertResponseRedirects('/yonetim/bolum/ayarlar');

        $client->followRedirect();
        $html = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString(self::CANARY, $html);
        self::assertSelectorTextContains('[data-testid="turnstile-secret-status"]', '••••ab12');
        self::assertSelectorExists('[data-testid="turnstile-secret-key"][value=""]');
        self::assertSelectorTextContains('[data-testid="turnstile-site-key"]', '');
        self::assertSame('public-site', $client->getCrawler()->filter('[data-testid="turnstile-site-key"]')->attr('value'));

        $row = $this->platformConnection()->fetchAssociative(
            "SELECT encrypted_value, last4 FROM storage_credential WHERE provider = 'turnstile' AND field_name = 'secret_key'",
        );
        self::assertIsArray($row);
        self::assertStringNotContainsString(self::CANARY, (string) $row['encrypted_value']);
        self::assertSame('ab12', $row['last4']);

        $metadata = (string) $this->platformConnection()->fetchOne(
            "SELECT metadata FROM security_audit_events WHERE action = 'turnstile_credentials_changed' ORDER BY occurred_at DESC LIMIT 1",
        );
        self::assertStringNotContainsString(self::CANARY, $metadata);
        self::assertStringContainsString('ab12', $metadata);
        self::assertStringNotContainsString(self::CANARY, $this->logContents());
    }

    public function testInvalidSecretSavesNothing(): void
    {
        $client = $this->adminClient($this->createUser('turnstile_admin_bad@example.com', UserRole::SuperAdmin), false);
        $client->request('POST', '/yonetim/bolum/ayarlar/guvenlik/anahtar', $this->payload($this->saveToken($client)));
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, (int) $this->platformConnection()->fetchOne("SELECT COUNT(*) FROM storage_credential WHERE provider = 'turnstile'"));
        self::assertStringNotContainsString(self::CANARY, (string) $client->getResponse()->getContent());
    }

    public function testFlagCannotBeEnabledBeforeKeysAndTestPass(): void
    {
        $client = $this->loggedInClient($this->createUser('turnstile_admin_flag@example.com', UserRole::SuperAdmin));
        $crawler = $client->request('GET', '/yonetim/bolum/ayarlar?sekme=ozellikler');
        $token = $crawler->filter('input[name="_token"]')->first()->attr('value');
        self::assertIsString($token);
        $client->request('POST', '/yonetim/bolum/ayarlar', [
            '_token' => $token,
            'expected_version' => '0',
            'features_submitted' => '1',
            'features' => ['registration', 'teacher_application', 'institution_application', 'public_qna', 'news', 'bot_protection'],
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Robot doğrulamasını açmak için anahtarları kaydet ve testi geç.');
    }

    public function testOnlySuperAdminCanSaveAndCsrfIsRequired(): void
    {
        $admin = $this->createUser('turnstile_admin_role@example.com', UserRole::Admin);
        $client = $this->loggedInClient($admin);
        $client->request('POST', '/yonetim/bolum/ayarlar/guvenlik/anahtar', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(403);

        $sa = $this->loggedInClient($this->createUser('turnstile_admin_csrf@example.com', UserRole::SuperAdmin));
        $sa->request('POST', '/yonetim/bolum/ayarlar/guvenlik/anahtar', ['site_key' => 'public-site']);
        self::assertResponseStatusCodeSame(403);
        $sa->request('POST', '/yonetim/bolum/ayarlar/guvenlik/anahtar', [
            '_token' => 'invalid',
            'site_key' => 'public-site',
            'secret_key' => self::CANARY,
            'current_password' => self::PASSWORD,
        ]);
        self::assertResponseStatusCodeSame(403);
    }

    private function adminClient(\App\Entity\User $user, bool $secretOk): KernelBrowser
    {
        $client = $this->loggedInClient($user);
        TurnstileHttpClient::override(new MockHttpClient(
            static function () use ($secretOk): MockResponse {
                $codes = $secretOk ? ['invalid-input-response'] : ['invalid-input-secret'];

                return new MockResponse(json_encode(['success' => false, 'error-codes' => $codes], \JSON_THROW_ON_ERROR));
            },
        ));

        return $client;
    }

    /**
     * @return array<string, string>
     */
    private function payload(string $token): array
    {
        return [
            '_token' => $token,
            'site_key' => 'public-site',
            'secret_key' => self::CANARY,
            'current_password' => self::PASSWORD,
        ];
    }

    private function saveToken(KernelBrowser $client): string
    {
        $crawler = $client->request('GET', '/yonetim/bolum/ayarlar?sekme=guvenlik');
        self::assertSelectorExists('[data-testid="platform-turnstile-card"]');
        $token = $crawler->filter('#turnstile-credential-save input[name="_token"]')->attr('value');
        self::assertIsString($token);

        return $token;
    }

    private function logContents(): string
    {
        $logsDir = static::getContainer()->getParameter('kernel.logs_dir');
        if (!\is_string($logsDir)) {
            return '';
        }
        $path = $logsDir.'/test.log';

        return is_file($path) ? (string) file_get_contents($path) : '';
    }
}
