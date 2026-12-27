<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Entity\User;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\FeatureFlag\FeatureFlag;
use App\FeatureFlag\FeatureFlags;
use App\PlatformSettings\PlatformSettingsManager;
use App\PlatformSettings\PlatformSettingsProvider;
use App\Repository\UserRepository;
use App\Service\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class AdminAuthMethodsHttpTest extends WebTestCase
{
    protected function tearDown(): void
    {
        try {
            self::ensureKernelShutdown();
            self::bootKernel();
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $c = $em->getConnection();
            $c->executeStatement("DELETE FROM security_audit_events WHERE actor_user_id IN (SELECT id FROM users WHERE normalized_email LIKE 'authm-%@example.com')");
            $c->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'authm-%@example.com'");
        } catch (\Throwable) {
        }
        parent::tearDown();
    }

    public function testSuperAdminSwitchesMethodsSafely(): void
    {
        $sa = $this->user('authm-sa@example.com', UserRole::SuperAdmin);
        $admin = $this->user('authm-admin@example.com', UserRole::Admin);
        $client = static::createClient();

        $client->loginUser($admin);
        $client->request('GET', '/yonetim/giris-yontemleri');
        self::assertResponseStatusCodeSame(403);

        $client->loginUser($sa);
        $page = $client->request('GET', '/yonetim/giris-yontemleri');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Giriş ve kayıt yöntemleri');
        self::assertSelectorExists('[data-method="microsoft"]');
        self::assertSelectorExists('[data-method="whatsapp"]');
        self::assertStringNotContainsString('style=', (string) $client->getResponse()->getContent());
        // Google is not connected in tests: the Google sign-up switch cannot be turned on.
        self::assertSelectorExists('[data-testid="auth-switch-google_signup"][disabled]');

        $form = $page->filter('[data-testid="auth-switch-registration"]')->closest('form');
        self::assertNotNull($form);
        $token = (string) $form->filter('input[name="_token"]')->attr('value');
        $version = (string) $form->filter('input[name="expected_version"]')->attr('value');

        $client->request('POST', '/yonetim/giris-yontemleri/registration', ['_token' => 'bad', 'expected_version' => $version, 'enabled' => '0']);
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/yonetim/giris-yontemleri/bot_protection', ['_token' => $token, 'expected_version' => $version, 'enabled' => '1']);
        self::assertResponseStatusCodeSame(404);
        $client->request('POST', '/yonetim/giris-yontemleri/google_signup', ['_token' => $token, 'expected_version' => $version, 'enabled' => '1']);
        $client->followRedirect();
        self::assertStringContainsString('önce Google ile giriş bağlantısını kur', (string) $client->getResponse()->getContent());
        self::assertFalse($this->flags()->isEnabled(FeatureFlag::GoogleSignup));

        try {
            $client->request('POST', '/yonetim/giris-yontemleri/registration', ['_token' => $token, 'expected_version' => $version, 'enabled' => '0']);
            self::assertResponseRedirects('/yonetim/giris-yontemleri', 303);
            $client->followRedirect();
            self::assertStringContainsString('Yeni kayıtlar kapatıldı.', (string) $client->getResponse()->getContent());
            self::assertFalse($this->flags()->isEnabled(FeatureFlag::Registration));
            // A stale version is refused (optimistic lock).
            $client->request('POST', '/yonetim/giris-yontemleri/registration', ['_token' => $token, 'expected_version' => $version, 'enabled' => '1']);
            $client->followRedirect();
            self::assertFalse($this->flags()->isEnabled(FeatureFlag::Registration));
        } finally {
            $provider = static::getContainer()->get(PlatformSettingsProvider::class);
            $manager = static::getContainer()->get(PlatformSettingsManager::class);
            self::assertInstanceOf(PlatformSettingsProvider::class, $provider);
            self::assertInstanceOf(PlatformSettingsManager::class, $manager);
            $manager->setFeature($sa->getId(), $provider->getFresh()->version, FeatureFlag::Registration, true);
        }
        self::assertTrue($this->flags()->isEnabled(FeatureFlag::Registration));
    }

    private function flags(): FeatureFlags
    {
        $provider = static::getContainer()->get(PlatformSettingsProvider::class);
        self::assertInstanceOf(PlatformSettingsProvider::class, $provider);
        $provider->invalidate();
        $flags = static::getContainer()->get(FeatureFlags::class);
        self::assertInstanceOf(FeatureFlags::class, $flags);

        return $flags;
    }

    private function user(string $email, UserRole $role): User
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $factory = static::getContainer()->get(UserFactory::class);
        self::assertInstanceOf(UserFactory::class, $factory);
        $initial = $role->isPrivilegedBootstrapRole() ? UserRole::Teacher : $role;
        $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', 'Yontem', 'Deneme', $initial);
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
