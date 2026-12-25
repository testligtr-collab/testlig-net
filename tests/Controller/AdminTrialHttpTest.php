<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\UserRepository;
use App\Service\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * M01 deneme üyeliği admin page: SuperAdmin only, CSRF protected, validates the choice.
 */
final class AdminTrialHttpTest extends WebTestCase
{
    protected function tearDown(): void
    {
        try {
            self::ensureKernelShutdown();
            self::bootKernel();
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $connection = $em->getConnection();
            $connection->executeStatement('DELETE FROM trial_settings');
            $connection->executeStatement("DELETE FROM security_audit_events WHERE action = 'trial_settings_updated'");
            $connection->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'admin-trial-%@example.com'");
        } catch (\Throwable) {
        }
        parent::tearDown();
    }

    public function testSuperAdminManagesTheTrialAndOthersCannot(): void
    {
        $sa = $this->user('admin-trial-sa@example.com', UserRole::SuperAdmin);
        $teacher = $this->user('admin-trial-teacher@example.com', UserRole::Teacher);

        $client = $this->clientFor($teacher);
        $client->request('GET', '/yonetim/deneme-uyeligi');
        self::assertContains($client->getResponse()->getStatusCode(), [302, 403]);

        $client = $this->clientFor($sa);
        $crawler = $client->request('GET', '/yonetim/deneme-uyeligi');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="trial-form"]');
        self::assertSelectorExists('[data-testid="trial-no-package"]');

        $client->request('POST', '/yonetim/deneme-uyeligi', ['_token' => 'bad', 'enabled' => '1', 'package' => '', 'days' => '7']);
        self::assertResponseStatusCodeSame(403);

        $token = (string) $crawler->filter('[data-testid="trial-form"] input[name="_token"]')->attr('value');
        $client->request('POST', '/yonetim/deneme-uyeligi', ['_token' => $token, 'enabled' => '1', 'package' => '', 'days' => '7']);
        self::assertResponseRedirects('/yonetim/deneme-uyeligi', 303);
        $client->followRedirect();
        self::assertStringContainsString('Denemeyi açmak için bir paket seç.', (string) $client->getResponse()->getContent());

        $client->request('POST', '/yonetim/deneme-uyeligi', ['_token' => $token, 'package' => '', 'days' => '10']);
        $client->followRedirect();
        self::assertStringContainsString('Deneme üyeliği ayarı kaydedildi.', (string) $client->getResponse()->getContent());
        self::assertSelectorExists('[data-testid="trial-days"][value="10"]');
        self::assertSelectorNotExists('[data-testid="trial-enabled"][checked]');
    }

    private function user(string $email, UserRole $role): User
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $factory = static::getContainer()->get(UserFactory::class);
        self::assertInstanceOf(UserFactory::class, $factory);
        $initial = $role->isPrivilegedBootstrapRole() ? UserRole::Teacher : $role;
        $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', 'Deneme', 'Yonetici', $initial);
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

    private function clientFor(User $user): KernelBrowser
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        $client->loginUser($user);

        return $client;
    }
}
