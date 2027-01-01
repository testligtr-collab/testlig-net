<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Entity\User;
use App\Enum\ModeratorModuleGrant;
use App\Enum\StaffSection;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\TigiAnswerRepository;
use App\Repository\UserRepository;
use App\Service\UserFactory;
use App\Service\UserModulePermissionManager;
use App\Tests\Support\RoleSectionsTestHelper;
use App\Tigi\TigiSeedService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class AdminTigiHttpTest extends WebTestCase
{
    private const PASSWORD = 'Guclu-Parola-123!';

    public function testAccessCsrfPreviewAndSave(): void
    {
        // Rol bölümleri varsayılan açık; bu test bölüm kapalıyken eski kuralı sınar (31.12.2026).
        RoleSectionsTestHelper::close(static::getContainer(), UserRole::Moderator, StaffSection::Tigi);
        self::ensureKernelShutdown();
        $client = static::createClient();
        $this->purge();
        $super = $this->user('g85b-sa@example.com', UserRole::SuperAdmin);
        $admin = $this->user('g85b-admin@example.com', UserRole::Admin);
        $moderator = $this->user('g85b-mod@example.com', UserRole::Moderator);
        $granted = $this->user('g85b-tigi-mod@example.com', UserRole::Moderator);
        $student = $this->user('g85b-student@example.com', UserRole::Student);
        $seed = static::getContainer()->get(TigiSeedService::class);
        self::assertInstanceOf(TigiSeedService::class, $seed);
        $seed->run($seed->defaultFile(), true, $super);
        $grants = static::getContainer()->get(UserModulePermissionManager::class);
        self::assertInstanceOf(UserModulePermissionManager::class, $grants);
        $grants->replace($super->getId(), $granted->getId(), 0, [ModeratorModuleGrant::TigiManage->value]);

        $client->request('GET', '/yonetim/tigi');
        self::assertResponseRedirects('/giris');

        $this->login($client, $student->getEmail());
        $client->request('GET', '/yonetim/tigi');
        self::assertResponseStatusCodeSame(403);

        self::ensureKernelShutdown();
        $client = static::createClient();
        $this->login($client, $admin->getEmail());
        $client->request('GET', '/yonetim/tigi');
        self::assertResponseStatusCodeSame(403);

        self::ensureKernelShutdown();
        $client = static::createClient();
        $this->login($client, $moderator->getEmail());
        $client->request('GET', '/yonetim/tigi');
        self::assertResponseStatusCodeSame(403);

        self::ensureKernelShutdown();
        $client = static::createClient();
        $this->login($client, $granted->getEmail());
        $client->request('GET', '/yonetim/tigi');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Tigi');

        self::ensureKernelShutdown();
        $client = static::createClient();
        $this->login($client, $super->getEmail());
        $crawler = $client->request('GET', '/yonetim/tigi');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Ücretli mi?');

        $client->request('POST', '/yonetim/tigi', ['soru' => 'ücretli mi']);
        self::assertResponseStatusCodeSame(403);

        $token = (string) $crawler->filter('input[name="_token"]')->attr('value');
        $client->request('POST', '/yonetim/tigi?bolum=genel&sekme=yanitlar', [
            '_token' => $token,
            'soru' => 'ücretli mi',
        ]);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="tigi-preview"]', 'ucret');

        $answer = static::getContainer()->get(TigiAnswerRepository::class);
        self::assertInstanceOf(TigiAnswerRepository::class, $answer);
        $row = $answer->findOneBySourceId('nedir');
        self::assertNotNull($row);
        $edit = $client->request('GET', '/yonetim/tigi/yanit/'.$row->getId()->toRfc4122());
        self::assertResponseIsSuccessful();
        $saveToken = (string) $edit->filter('input[name="_token"]')->attr('value');
        $client->request('POST', '/yonetim/tigi/yanit/'.$row->getId()->toRfc4122(), [
            '_token' => $saveToken,
            'soru' => 'Testlig nedir?',
            'anahtar' => "testlig nedir\nne işe yarar",
            'yanit' => 'Testlig bir eğitim platformudur.',
            'kanal' => 'ikisi',
            'sira' => '1',
            'aktif' => '1',
            'dugme_etiket' => ['Kayıt ol', '', ''],
            'dugme_route' => ['app_register', '', ''],
        ]);
        self::assertResponseRedirects('/yonetim/tigi/yanit/'.$row->getId()->toRfc4122());
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $em->clear();
        $updated = $answer->findOneBySourceId('nedir');
        self::assertNotNull($updated);
        self::assertSame('Testlig bir eğitim platformudur.', $updated->getAnswer());
    }

    private function purge(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $connection = $em->getConnection();
        $connection->executeStatement('DELETE FROM tigi_unanswered_days');
        $connection->executeStatement('DELETE FROM user_tigi_preferences');
        $connection->executeStatement('DELETE FROM tigi_answers');
        $connection->executeStatement('DELETE FROM tigi_chips');
        $connection->executeStatement('DELETE FROM tigi_settings');
        $connection->executeStatement("DELETE FROM user_module_permissions WHERE user_id IN (SELECT id FROM users WHERE normalized_email LIKE 'g85b-%@example.com')");
        $connection->executeStatement("DELETE FROM user_module_permission_states WHERE user_id IN (SELECT id FROM users WHERE normalized_email LIKE 'g85b-%@example.com')");
        $connection->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'g85b-%@example.com'");
        $em->clear();
    }

    private function login(KernelBrowser $client, string $email): void
    {
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        $user = $users->findOneByEmail($email);
        self::assertInstanceOf(User::class, $user);
        $client->loginUser($user);
    }

    private function user(string $email, UserRole $role): User
    {
        $factory = static::getContainer()->get(UserFactory::class);
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserFactory::class, $factory);
        self::assertInstanceOf(UserRepository::class, $users);
        $initial = $role->isPrivilegedBootstrapRole() ? UserRole::Teacher : $role;
        $user = $factory->createAndPersist($email, self::PASSWORD, 'Ad', 'Soyad', $initial);
        $user->markEmailVerified(new \DateTimeImmutable('2026-01-01 00:00:00'));
        $user->transitionTo(UserStatus::Active);
        if ($initial !== $role) {
            $user->addGlobalRole($role);
        }
        $users->save($user);

        return $user;
    }

    protected function tearDown(): void
    {
        try {
            RoleSectionsTestHelper::reset(static::getContainer());
        } catch (\Throwable) {
        }
        parent::tearDown();
    }
}
