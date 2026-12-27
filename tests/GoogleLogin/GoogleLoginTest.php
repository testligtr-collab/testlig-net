<?php

declare(strict_types=1);

namespace App\Tests\GoogleLogin;

use App\Entity\User;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\GoogleLogin\GoogleLogin;
use App\GoogleLogin\GoogleLoginException;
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

final class GoogleLoginTest extends WebTestCase
{
    private const CLIENT_ID = '123456789012-abcdefghij0123456789.apps.googleusercontent.com';

    protected function tearDown(): void
    {
        try {
            self::ensureKernelShutdown();
            self::bootKernel();
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $c = $em->getConnection();
            $c->executeStatement('DELETE FROM user_google_identities');
            $c->executeStatement('DELETE FROM google_login_settings');
            $c->executeStatement("DELETE FROM security_audit_events WHERE actor_user_id IN (SELECT id FROM users WHERE normalized_email LIKE 'glogin-%@example.com')");
            $c->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'glogin-%@example.com'");
        } catch (\Throwable) {
        }
        parent::tearDown();
    }

    public function testAdminSavesTheClientAndTheLoginPageOffersGoogle(): void
    {
        $sa = $this->user('glogin-sa@example.com', UserRole::SuperAdmin);
        $admin = $this->user('glogin-admin@example.com', UserRole::Admin);
        self::ensureKernelShutdown();
        $client = static::createClient();
        $client->request('GET', '/giris');
        self::assertSelectorNotExists('[data-testid="login-google"]');
        $client->request('GET', '/giris/google');
        self::assertResponseRedirects('/giris');

        $client->loginUser($admin);
        $client->request('GET', '/yonetim/google-giris');
        self::assertResponseStatusCodeSame(403);

        $client->loginUser($sa);
        $crawler = $client->request('GET', '/yonetim/google-giris');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('/giris/google/donus', (string) $client->getResponse()->getContent());
        $token = (string) $crawler->filter('[data-testid="google-login-form"] input[name="_token"]')->attr('value');
        $client->request('POST', '/yonetim/google-giris', ['_token' => 'bad']);
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/yonetim/google-giris', ['_token' => $token, 'current_password' => 'yanlis', 'enabled' => '1', 'client_id' => self::CLIENT_ID, 'client_secret' => 'GOCSPX-secretvalue123']);
        $client->followRedirect();
        self::assertStringContainsString('Mevcut parolan doğrulanamadı.', (string) $client->getResponse()->getContent());
        $client->request('POST', '/yonetim/google-giris', ['_token' => $token, 'current_password' => 'Guclu-Parola-123!', 'enabled' => '1', 'client_id' => self::CLIENT_ID, 'client_secret' => 'GOCSPX-secretvalue123']);
        $client->followRedirect();
        $page = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Google ile giriş ayarı kaydedildi.', $page);
        self::assertStringContainsString('••••e123', $page);
        self::assertStringNotContainsString('GOCSPX-secretvalue123', $page);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        self::assertStringNotContainsString('GOCSPX', (string) $em->getConnection()->fetchOne('SELECT client_secret_cipher FROM google_login_settings'));

        $client->request('GET', '/cikis');
        self::ensureKernelShutdown();
        $client = static::createClient();
        $client->request('GET', '/giris');
        self::assertSelectorExists('[data-testid="login-google"]');
        $client->request('GET', '/giris/google');
        $location = (string) $client->getResponse()->headers->get('Location');
        self::assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $location);
        self::assertStringContainsString('client_id='.urlencode(self::CLIENT_ID), $location);
        self::assertStringContainsString('redirect_uri='.urlencode('http://localhost/giris/google/donus'), $location);
        $client->request('GET', '/giris/google/donus?state=wrong&code=abc');
        self::assertResponseRedirects('/giris');
        $client->followRedirect();
        self::assertStringContainsString('süresi doldu ya da bozuldu', (string) $client->getResponse()->getContent());
    }

    public function testCallbackSignsInOnlyAVerifiedExistingNonStaffAccount(): void
    {
        $sa = $this->user('glogin-sa2@example.com', UserRole::SuperAdmin);
        $student = $this->user('glogin-student@example.com', UserRole::Student);
        self::bootKernel();
        $container = static::getContainer();
        $real = $container->get(GoogleLogin::class);
        self::assertInstanceOf(GoogleLogin::class, $real);
        $real->save($this->fresh($sa), 'Guclu-Parola-123!', true, self::CLIENT_ID, 'GOCSPX-secretvalue123');

        $flow = function (array $userinfo) use ($container): User {
            $http = new MockHttpClient([
                new MockResponse((string) json_encode(['access_token' => 'tok']), ['http_code' => 200]),
                new MockResponse((string) json_encode($userinfo), ['http_code' => 200]),
            ]);
            $google = new GoogleLogin(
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
            $url = $google->authorizationUrl($session, 'https://testlig.net/giris/google/donus');
            parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);

            $state = $query['state'] ?? '';
            self::assertIsString($state);

            return $google->accountFor($session, $state, 'the-code', 'https://testlig.net/giris/google/donus');
        };

        $signedIn = $flow(['sub' => '1001', 'email' => 'GLOGIN-student@example.com', 'email_verified' => true]);
        self::assertTrue($signedIn->getId()->equals($student->getId()));
        // Same Google account again: found by its linked sub.
        self::assertTrue($flow(['sub' => '1001', 'email' => 'changed@gmail.com', 'email_verified' => true])->getId()->equals($student->getId()));
        // Verified Google identity without an account: hands over to the sign-up step (never signs in).
        try {
            $flow(['sub' => '1003', 'email' => 'glogin-nobody@example.com', 'email_verified' => true, 'given_name' => 'Ada', 'family_name' => 'Yıldız']);
            self::fail('Unknown account must not sign in.');
        } catch (\App\GoogleLogin\GoogleSignupRequiredException $claims) {
            self::assertSame('1003', $claims->sub);
            self::assertSame('Ada', $claims->givenName);
        }
        foreach ([
            [['sub' => '1002', 'email' => 'glogin-student@example.com', 'email_verified' => true], 'başka bir Google hesabına bağlı'],
            [['sub' => '1004', 'email' => 'glogin-sa2@example.com', 'email_verified' => true], 'Yönetici hesapları Google ile giremez'],
            [['sub' => '1005', 'email' => 'glogin-student@example.com', 'email_verified' => false], 'doğrulanmamış'],
        ] as [$info, $message]) {
            try {
                $flow($info);
                self::fail('Must refuse: '.$message);
            } catch (GoogleLoginException $exception) {
                self::assertStringContainsString($message, $exception->getMessage());
            }
        }
    }

    public function testGoogleSignupCreatesAVerifiedAccountOnlyWhenSwitchedOn(): void
    {
        $sa = $this->user('glogin-sa3@example.com', UserRole::SuperAdmin);
        self::bootKernel();
        $container = static::getContainer();
        $this->get($container, GoogleLogin::class)->save($this->fresh($sa), 'Guclu-Parola-123!', true, self::CLIENT_ID, 'GOCSPX-secretvalue123');
        $signup = $this->get($container, \App\GoogleLogin\GoogleSignup::class);
        $settings = $this->get($container, \App\PlatformSettings\PlatformSettingsManager::class);
        $provider = $this->get($container, \App\PlatformSettings\PlatformSettingsProvider::class);
        $session = new Session(new MockArraySessionStorage());
        $claims = new \App\GoogleLogin\GoogleSignupRequiredException('2001', 'glogin-new@example.com', 'Ada', 'Yıldız');

        // Switched off by default: nothing is created.
        self::assertFalse($signup->isOpen());
        $signup->remember($session, $claims);
        try {
            $signup->complete($session, \App\Enum\RegistrationFlow::Student, 'Ada', 'Yıldız');
            self::fail('Closed sign-up must refuse.');
        } catch (GoogleLoginException $exception) {
            self::assertStringContainsString('kapalı', $exception->getMessage());
        }

        $settings->setFeature($sa->getId(), $provider->getFresh()->version, \App\FeatureFlag\FeatureFlag::GoogleSignup, true);
        try {
            self::assertTrue($signup->isOpen());
            $user = $signup->complete($session, \App\Enum\RegistrationFlow::Parent, ' Ada ', 'Yıldız');
            self::assertSame('glogin-new@example.com', $user->getEmail());
            self::assertSame(UserStatus::Active, $user->getStatus());
            self::assertNotNull($user->getEmailVerifiedAt());
            self::assertContains(UserRole::Parent->value, $user->getRoles());
            self::assertNotContains(UserRole::Admin->value, $user->getRoles());
            self::assertNull($signup->pending($session));

            // The same Google identity cannot open a second account, and an expired step is refused.
            $signup->remember($session, $claims);
            try {
                $signup->complete($session, \App\Enum\RegistrationFlow::Student, 'Ada', 'Yıldız');
                self::fail('Duplicate must refuse.');
            } catch (GoogleLoginException $exception) {
                self::assertStringContainsString('zaten bir Testlig hesabı var', $exception->getMessage());
            }
            $session->set('google_signup_pending', ['sub' => '2002', 'email' => 'glogin-late@example.com', 'given' => 'A', 'family' => 'B', 'at' => time() - 3600]);
            try {
                $signup->complete($session, \App\Enum\RegistrationFlow::Student, 'A', 'B');
                self::fail('Expired step must refuse.');
            } catch (GoogleLoginException $exception) {
                self::assertStringContainsString('süresi doldu', $exception->getMessage());
            }
        } finally {
            $settings->setFeature($sa->getId(), $provider->getFresh()->version, \App\FeatureFlag\FeatureFlag::GoogleSignup, false);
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
