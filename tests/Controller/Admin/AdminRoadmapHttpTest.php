<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Entity\User;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\UserRepository;
use App\Service\Admin\AdminSectionCatalog;
use App\Service\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class AdminRoadmapHttpTest extends WebTestCase
{
    public function testSuperAdminAndAdminCanOpenRoadmap(): void
    {
        foreach ([UserRole::SuperAdmin, UserRole::Admin] as $role) {
            $email = 'roadmap_'.$role->value.'@example.com';
            $client = static::createClient();
            $client->loginUser($this->user($client, $email, $role));
            $client->request('GET', '/yonetim/yol-haritasi');
            self::assertResponseIsSuccessful();
            self::assertCount(\count(AdminSectionCatalog::all()), $client->getCrawler()->filter('.admin-roadmap-card'));
            self::ensureKernelShutdown();
        }
    }

    public function testOtherRolesDenied(): void
    {
        foreach ([UserRole::Teacher, UserRole::Moderator] as $role) {
            $email = 'roadmap_denied_'.$role->value.'@example.com';
            $client = static::createClient();
            $client->loginUser($this->user($client, $email, $role));
            $client->request('GET', '/yonetim/yol-haritasi');
            self::assertResponseStatusCodeSame(403);
            self::ensureKernelShutdown();
        }

        $anon = static::createClient();
        $anon->request('GET', '/yonetim/yol-haritasi');
        self::assertResponseRedirects('/giris');
    }

    private function user(KernelBrowser $client, string $email, UserRole $role): User
    {
        $factory = static::getContainer()->get(UserFactory::class);
        self::assertInstanceOf(UserFactory::class, $factory);
        $initial = $role->isPrivilegedBootstrapRole() ? UserRole::Teacher : $role;
        $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', 'Road', 'Map', $initial);
        $user->markEmailVerified(new \DateTimeImmutable('2026-01-01 00:00:00'));
        $user->transitionTo(UserStatus::Active);
        if ($initial !== $role) {
            $user->addGlobalRole($role);
        }
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        $users->save($user);
        $fresh = $users->find($user->getId());
        self::assertInstanceOf(User::class, $fresh);

        return $fresh;
    }

    protected function tearDown(): void
    {
        try {
            self::ensureKernelShutdown();
            self::bootKernel();
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $em->getConnection()->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'roadmap_%@example.com'");
            $em->getConnection()->close();
        } catch (\Throwable) {
        }
        parent::tearDown();
    }
}
