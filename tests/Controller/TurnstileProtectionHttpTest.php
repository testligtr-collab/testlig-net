<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Enum\UserRole;
use App\PlatformSettings\PlatformSettingsProvider;
use App\Repository\UserRepository;
use App\Storage\StorageCredentialCipher;
use App\Storage\StorageCredentialSource;
use App\Tests\Support\PlatformSettingsTestSupport;
use App\Turnstile\TurnstileHttpClient;
use App\Turnstile\TurnstileOutageStore;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class TurnstileProtectionHttpTest extends WebTestCase
{
    use PlatformSettingsTestSupport;

    private const CANARY = 'canary-turnstile-secret-zz99';
    private const SITE = 'public-site-key';

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanupPlatformSettings('turnstile_http_%@example.com');
        $this->deleteRegisteredUsers();
        $this->clearTurnstileCache();
    }

    protected function tearDown(): void
    {
        $this->cleanupPlatformSettings('turnstile_http_%@example.com');
        $this->deleteRegisteredUsers();
        TurnstileHttpClient::override(null);
        $this->clearTurnstileCache();
        parent::tearDown();
    }

    public function testFlagOffLeavesFormsWorkingAndLoadsNoCloudflareScript(): void
    {
        $client = $this->browser();
        $client->request('GET', '/kayit/ogrenci');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('challenges.cloudflare.com', (string) $client->getResponse()->getContent());
        self::assertSelectorNotExists('[data-testid="turnstile-widget"]');
        self::assertStringNotContainsString('challenges.cloudflare.com', (string) $client->getResponse()->headers->get('Content-Security-Policy'));

        $client->request('GET', '/');
        self::assertStringNotContainsString('challenges.cloudflare.com', (string) $client->getResponse()->getContent());

        $this->submitRegistration($client, 'turnstile-off@example.com');
        self::assertResponseRedirects('/kayit/eposta-kontrol');
    }

    public function testFlagOnRejectsATokenlessPostAndAcceptsAMockedSuccess(): void
    {
        $this->enableProtection();
        $client = $this->mockedClient(static fn (): MockResponse => new MockResponse(json_encode([
            'success' => true,
            'action' => 'register',
            'hostname' => 'localhost',
        ], \JSON_THROW_ON_ERROR)));

        $client->request('GET', '/kayit/ogrenci');
        self::assertSelectorExists('[data-testid="turnstile-widget"]');
        self::assertStringContainsString('challenges.cloudflare.com', (string) $client->getResponse()->getContent());
        self::assertStringContainsString('challenges.cloudflare.com', (string) $client->getResponse()->headers->get('Content-Security-Policy'));
        self::assertStringContainsString('Bu formu göndermek için JavaScript gerekiyor', (string) $client->getResponse()->getContent());

        $this->submitRegistration($client, 'turnstile-missing@example.com');
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Güvenlik doğrulaması tamamlanamadı');
        self::assertNull($this->findUser('turnstile-missing@example.com'));

        $this->submitRegistration($client, 'turnstile-ok@example.com', 'token-ok');
        self::assertResponseRedirects('/kayit/eposta-kontrol');
        self::assertNotNull($this->findUser('turnstile-ok@example.com'));
        self::assertStringNotContainsString(self::CANARY, (string) $client->getResponse()->getContent());
    }

    public function testFailedVerificationIsRejected(): void
    {
        $this->enableProtection();
        $client = $this->mockedClient(static fn (): MockResponse => new MockResponse(json_encode([
            'success' => false,
            'error-codes' => ['invalid-input-response'],
        ], \JSON_THROW_ON_ERROR)));

        $this->submitRegistration($client, 'turnstile-bad@example.com', 'token-bad');
        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->findUser('turnstile-bad@example.com'));
    }

    public function testTimeoutRejectsTheFormAndMarksTheOutage(): void
    {
        $this->enableProtection();
        $client = $this->mockedClient(static function (): MockResponse {
            throw new TransportException('timeout');
        });

        $this->submitRegistration($client, 'turnstile-timeout@example.com', 'token-timeout');
        self::assertResponseStatusCodeSame(503);
        self::assertSelectorTextContains('body', 'Güvenlik doğrulaması şu an yapılamadı, birkaç dakika sonra tekrar dene');
        self::assertNull($this->findUser('turnstile-timeout@example.com'));

        $log = $this->logContents();
        self::assertStringContainsString('Turnstile siteverify unavailable.', $log);
        self::assertStringNotContainsString(self::CANARY, $log);

        $outages = static::getContainer()->get(TurnstileOutageStore::class);
        self::assertInstanceOf(TurnstileOutageStore::class, $outages);
        self::assertTrue($outages->isUnavailable());
    }

    public function testLoginAsksForTurnstileOnlyAfterThreeFailures(): void
    {
        $this->createUser('turnstile_http_login@example.com', UserRole::Student);
        $this->enableProtection();
        $client = $this->mockedClient(static fn (): MockResponse => new MockResponse(json_encode([
            'success' => true,
            'action' => 'login',
            'hostname' => 'localhost',
        ], \JSON_THROW_ON_ERROR)));
        $client->setServerParameter('REMOTE_ADDR', '203.0.113.'.random_int(50, 200));

        $client->request('GET', '/giris');
        self::assertSelectorNotExists('[data-testid="turnstile-widget"]');

        for ($attempt = 1; $attempt <= 3; ++$attempt) {
            $this->submitLogin($client, 'turnstile_http_login@example.com', 'yanlis-parola');
            self::assertResponseRedirects('/giris');
        }

        $client->request('GET', '/giris');
        self::assertSelectorExists('[data-testid="turnstile-widget"]');

        $this->submitLogin($client, 'turnstile_http_login@example.com', 'Guclu-Parola-123!');
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Güvenlik doğrulaması tamamlanamadı');
    }

    /**
     * @param callable(): MockResponse $responder
     */
    private function mockedClient(callable $responder): KernelBrowser
    {
        TurnstileHttpClient::override(new MockHttpClient($responder));

        return $this->browser();
    }

    private function enableProtection(): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $cipher = static::getContainer()->get(StorageCredentialCipher::class);
        self::assertInstanceOf(StorageCredentialCipher::class, $cipher);
        $conn = $this->platformConnection();
        $now = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        foreach (['site_key' => self::SITE, 'secret_key' => self::CANARY] as $field => $plain) {
            $conn->insert('storage_credential', [
                'provider' => 'turnstile',
                'field_name' => $field,
                'encrypted_value' => $cipher->encrypt($plain),
                'last4' => 'secret_key' === $field ? 'zz99' : null,
                'version' => 1,
                'updated_at' => $now,
            ]);
        }
        $conn->executeStatement(
            'INSERT INTO storage_connection_probes (provider, succeeded, tested_at) VALUES (?, 1, ?)',
            ['turnstile', $now],
        );
        $this->seedSettingsRow(['feature_flags' => [
            'registration' => true,
            'teacher_application' => true,
            'institution_application' => true,
            'public_qna' => true,
            'news' => true,
            'bot_protection' => true,
        ]]);
        $source = static::getContainer()->get(StorageCredentialSource::class);
        if ($source instanceof StorageCredentialSource) {
            $source->invalidate();
        }
        $provider = static::getContainer()->get(PlatformSettingsProvider::class);
        if ($provider instanceof PlatformSettingsProvider) {
            $provider->invalidate();
        }
        self::ensureKernelShutdown();
    }

    private function submitRegistration(KernelBrowser $client, string $email, ?string $token = null): void
    {
        // Wide benchmark range so suite-wide registration_ip limiter windows never collide.
        $client->setServerParameter('REMOTE_ADDR', '198.18.'.random_int(0, 255).'.'.random_int(1, 254));
        $crawler = $client->request('GET', '/kayit/ogrenci');
        $form = $crawler->selectButton('Kayıt ol')->form([
            'registration_form[firstName]' => 'Ayşe',
            'registration_form[lastName]' => 'Yılmaz',
            'registration_form[email]' => $email,
            'registration_form[plainPassword][first]' => 'Guclu-Parola-123!',
            'registration_form[plainPassword][second]' => 'Guclu-Parola-123!',
            'registration_form[agreeTerms]' => true,
        ]);
        $values = $form->getPhpValues();
        if (null !== $token) {
            $values['cf-turnstile-response'] = $token;
        }
        $client->request('POST', '/kayit/ogrenci', $values);
    }

    private function submitLogin(KernelBrowser $client, string $email, string $password, ?string $token = null): void
    {
        $crawler = $client->request('GET', '/giris');
        $csrf = $crawler->filter('input[name="_csrf_token"]')->attr('value');
        self::assertIsString($csrf);
        $payload = [
            '_username' => $email,
            '_password' => $password,
            '_csrf_token' => $csrf,
        ];
        if (null !== $token) {
            $payload['cf-turnstile-response'] = $token;
        }
        $client->request('POST', '/giris', $payload);
    }

    private function findUser(string $email): ?object
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);

        return $users->findOneByNormalizedEmail(strtolower($email));
    }

    private function deleteRegisteredUsers(): void
    {
        try {
            self::ensureKernelShutdown();
            self::bootKernel();
            $conn = static::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class);
            if ($conn instanceof \Doctrine\ORM\EntityManagerInterface) {
                $conn->getConnection()->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'turnstile-%@example.com'");
            }
            self::ensureKernelShutdown();
        } catch (\Throwable) {
        }
    }

    private function clearTurnstileCache(): void
    {
        try {
            self::ensureKernelShutdown();
            self::bootKernel();
            $cache = static::getContainer()->get('cache.app');
            if ($cache instanceof \Symfony\Contracts\Cache\CacheInterface && method_exists($cache, 'clear')) {
                $cache->clear();
            }
            self::ensureKernelShutdown();
        } catch (\Throwable) {
        }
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
