<?php

declare(strict_types=1);

namespace App\Tests\MicrosoftLogin;

use App\Entity\User;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\MicrosoftLogin\MicrosoftLogin;
use App\MicrosoftLogin\MicrosoftLoginException;
use App\Repository\UserRepository;
use App\Service\ActiveVerifiedUserPolicy;
use App\Service\EmailNormalizer;
use App\Service\SecurityAuditRecorder;
use App\Service\UserFactory;
use App\Storage\StorageCredentialCipher;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class MicrosoftLoginTest extends WebTestCase
{
    private const CLIENT_ID = '0f1e2d3c-4b5a-6978-8a9b-0c1d2e3f4a5b';

    protected function tearDown(): void
    {
        try {
            self::ensureKernelShutdown();
            self::bootKernel();
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $c = $em->getConnection();
            $c->executeStatement('DELETE FROM user_microsoft_identities');
            $c->executeStatement('DELETE FROM microsoft_login_settings');
            $c->executeStatement("DELETE FROM security_audit_events WHERE actor_user_id IN (SELECT id FROM users WHERE normalized_email LIKE 'mslogin-%@example.com')");
            $c->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'mslogin-%'");
        } catch (\Throwable) {
        }
        parent::tearDown();
    }

    public function testAdminSavesTheClientAndTheLoginPageOffersOutlook(): void
    {
        $sa = $this->user('mslogin-sa@example.com', UserRole::SuperAdmin);
        $admin = $this->user('mslogin-admin@example.com', UserRole::Admin);
        self::ensureKernelShutdown();
        $client = static::createClient();
        $client->request('GET', '/giris');
        self::assertSelectorNotExists('[data-testid="login-microsoft"]');
        $client->request('GET', '/giris/microsoft');
        self::assertResponseRedirects('/giris');

        $client->loginUser($admin);
        $client->request('GET', '/yonetim/microsoft-giris');
        self::assertResponseStatusCodeSame(403);

        $client->loginUser($sa);
        $crawler = $client->request('GET', '/yonetim/microsoft-giris');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('/giris/microsoft/donus', (string) $client->getResponse()->getContent());
        $token = (string) $crawler->filter('[data-testid="microsoft-login-form"] input[name="_token"]')->attr('value');
        $client->request('POST', '/yonetim/microsoft-giris', ['_token' => 'bad']);
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/yonetim/microsoft-giris', ['_token' => $token, 'current_password' => 'yanlis', 'enabled' => '1', 'client_id' => self::CLIENT_ID, 'client_secret' => 'Abc8Q~secretvalue123']);
        $client->followRedirect();
        self::assertStringContainsString('Mevcut parolan doğrulanamadı.', (string) $client->getResponse()->getContent());
        $client->request('POST', '/yonetim/microsoft-giris', ['_token' => $token, 'current_password' => 'Guclu-Parola-123!', 'enabled' => '1', 'client_id' => self::CLIENT_ID, 'client_secret' => 'Abc8Q~secretvalue123']);
        $client->followRedirect();
        $page = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Hotmail/Outlook ile giriş ayarı kaydedildi.', $page);
        self::assertStringContainsString('••••e123', $page);
        self::assertStringNotContainsString('Abc8Q~secretvalue123', $page);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        self::assertStringNotContainsString('Abc8Q~', (string) $em->getConnection()->fetchOne('SELECT client_secret_cipher FROM microsoft_login_settings'));

        $client->request('GET', '/cikis');
        self::ensureKernelShutdown();
        $client = static::createClient();
        $client->request('GET', '/giris');
        self::assertSelectorExists('[data-testid="login-microsoft"]');
        $client->request('GET', '/giris/microsoft');
        $location = (string) $client->getResponse()->headers->get('Location');
        self::assertStringStartsWith('https://login.microsoftonline.com/consumers/oauth2/v2.0/authorize?', $location);
        self::assertStringContainsString('client_id='.urlencode(self::CLIENT_ID), $location);
        self::assertStringContainsString('redirect_uri='.urlencode('http://localhost/giris/microsoft/donus'), $location);
        $client->request('GET', '/giris/microsoft/donus?state=wrong&code=abc');
        self::assertResponseRedirects('/giris');
        $client->followRedirect();
        self::assertStringContainsString('süresi doldu ya da bozuldu', (string) $client->getResponse()->getContent());
    }

    public function testCallbackSignsInOnlyAVerifiedExistingNonStaffAccount(): void
    {
        $sa = $this->user('mslogin-sa2@example.com', UserRole::SuperAdmin);
        $student = $this->user('mslogin-student@example.com', UserRole::Student);
        self::bootKernel();
        $container = static::getContainer();
        $real = $container->get(MicrosoftLogin::class);
        self::assertInstanceOf(MicrosoftLogin::class, $real);
        $real->save($this->fresh($sa), 'Guclu-Parola-123!', true, self::CLIENT_ID, 'Abc8Q~secretvalue123');

        $flow = function (array $userinfo) use ($container): User {
            $http = new MockHttpClient([
                new MockResponse((string) json_encode(['access_token' => 'tok']), ['http_code' => 200]),
                new MockResponse((string) json_encode($userinfo), ['http_code' => 200]),
            ]);
            $microsoft = new MicrosoftLogin(
                $this->get($container, EntityManagerInterface::class),
                $this->get($container, StorageCredentialCipher::class),
                $http,
                $this->get($container, UserRepository::class),
                $this->get($container, EmailNormalizer::class),
                $this->get($container, ActiveVerifiedUserPolicy::class),
                $this->get($container, UserPasswordHasherInterface::class),
                $this->get($container, SecurityAuditRecorder::class),
                $this->get($container, ClockInterface::class),
            );
            $session = new Session(new MockArraySessionStorage());
            $url = $microsoft->authorizationUrl($session, 'https://testlig.net/giris/microsoft/donus');
            parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);

            $state = $query['state'] ?? '';
            self::assertIsString($state);

            return $microsoft->accountFor($session, $state, 'the-code', 'https://testlig.net/giris/microsoft/donus');
        };

        $signedIn = $flow(['sub' => '1001', 'email' => 'MSLOGIN-student@example.com', 'email_verified' => true]);
        self::assertTrue($signedIn->getId()->equals($student->getId()));
        // Same Microsoft account again: found by its linked sub.
        self::assertTrue($flow(['sub' => '1001', 'email' => 'changed@gmail.com', 'email_verified' => true])->getId()->equals($student->getId()));
        // Microsoft identity without an account: hands over to the sign-up step (never signs in).
        try {
            $flow(['sub' => '1003', 'email' => 'mslogin-nobody@example.com', 'email_verified' => true, 'given_name' => 'Ada', 'family_name' => 'Yıldız']);
            self::fail('Unknown account must not sign in.');
        } catch (\App\MicrosoftLogin\MicrosoftSignupRequiredException $claims) {
            self::assertSame('1003', $claims->sub);
            self::assertSame('Ada', $claims->givenName);
        }
        foreach ([
            [['sub' => '1002', 'email' => 'mslogin-student@example.com', 'email_verified' => true], 'başka bir Microsoft hesabına bağlı'],
            [['sub' => '1004', 'email' => 'mslogin-sa2@example.com', 'email_verified' => true], 'Yönetici hesapları Hotmail/Outlook ile giremez'],
            [['sub' => '1005'], 'e-posta adresi alınamadı'],
            [['sub' => '1006', 'email' => 'not-an-email'], 'e-posta adresi alınamadı'],
        ] as [$info, $message]) {
            try {
                $flow($info);
                self::fail('Must refuse: '.$message);
            } catch (MicrosoftLoginException $exception) {
                self::assertStringContainsString($message, $exception->getMessage());
            }
        }
    }

    public function testOutlookSignupLinksTheMicrosoftIdentityOnlyWhenSwitchedOn(): void
    {
        $sa = $this->user('mslogin-sa3@example.com', UserRole::SuperAdmin);
        self::bootKernel();
        $container = static::getContainer();
        $this->get($container, MicrosoftLogin::class)->save($this->fresh($sa), 'Guclu-Parola-123!', true, self::CLIENT_ID, 'Abc8Q~secretvalue123');
        $signup = $this->get($container, \App\GoogleLogin\GoogleSignup::class);
        $settings = $this->get($container, \App\PlatformSettings\PlatformSettingsManager::class);
        $provider = $this->get($container, \App\PlatformSettings\PlatformSettingsProvider::class);
        $session = new Session(new MockArraySessionStorage());
        $signup->remember($session, new \App\MicrosoftLogin\MicrosoftSignupRequiredException('AAAAAAAAAAAAAAAAAAAAAMsSub', 'mslogin-new@outlook.com', 'Can', 'Ak'));
        self::assertFalse($signup->isOpen(\App\GoogleLogin\GoogleSignup::MICROSOFT));
        self::assertSame('microsoft', $signup->pending($session)['provider'] ?? null);

        $settings->setFeature($sa->getId(), $provider->getFresh()->version, \App\FeatureFlag\FeatureFlag::MicrosoftSignup, true);
        try {
            // Google sign-up stays closed: switches are independent.
            self::assertFalse($signup->isOpen(\App\GoogleLogin\GoogleSignup::GOOGLE));
            $user = $signup->complete($session, \App\Enum\RegistrationFlow::Student, 'Can', 'Ak');
            self::assertSame(UserStatus::Active, $user->getStatus());
            $em = $this->get($container, EntityManagerInterface::class);
            $identity = $em->find(\App\Entity\UserMicrosoftIdentity::class, $user->getId());
            self::assertInstanceOf(\App\Entity\UserMicrosoftIdentity::class, $identity);
            self::assertSame('AAAAAAAAAAAAAAAAAAAAAMsSub', $identity->getMicrosoftSub());
        } finally {
            $settings->setFeature($sa->getId(), $provider->getFresh()->version, \App\FeatureFlag\FeatureFlag::MicrosoftSignup, false);
        }
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    private function get(\Symfony\Component\DependencyInjection\ContainerInterface $container, string $id): object
    {
        $service = $container->get($id);
        self::assertInstanceOf($id, $service);

        return $service;
    }

    private function fresh(User $user): User
    {
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        $fresh = $users->find($user->getId());
        self::assertInstanceOf(User::class, $fresh);

        return $fresh;
    }

    private function user(string $email, UserRole $role): User
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $factory = static::getContainer()->get(UserFactory::class);
        self::assertInstanceOf(UserFactory::class, $factory);
        $initial = $role->isPrivilegedBootstrapRole() ? UserRole::Teacher : $role;
        $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', 'Google', 'Deneme', $initial);
        $user->markEmailVerified(new \DateTimeImmutable('2026-01-01 00:00:00'));
        $user->transitionTo(UserStatus::Active);
        if ($initial !== $role) {
            $user->addGlobalRole($role);
        }
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        $users->save($user);
        self::ensureKernelShutdown();

        return $user;
    }
}
