<?php

declare(strict_types=1);

namespace App\Tests\DataImport;

use App\Entity\User;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\UserRepository;
use App\Service\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class AdminDataImportHttpTest extends WebTestCase
{
    private const PASSWORD = 'Guclu-Parola-123!';

    protected function setUp(): void
    {
        parent::setUp();
        $this->purgeTigi();
    }

    protected function tearDown(): void
    {
        try {
            self::ensureKernelShutdown();
            self::bootKernel();
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $c = $em->getConnection();
            $c->executeStatement('DELETE FROM tigi_chips');
            $c->executeStatement('DELETE FROM tigi_answers');
            $c->executeStatement('DELETE FROM tigi_settings');
            $c->executeStatement("DELETE FROM security_audit_events WHERE actor_user_id IN (SELECT id FROM users WHERE normalized_email LIKE 'dimport-%@example.com')");
            $c->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'dimport-%@example.com'");
        } catch (\Throwable) {
        }
        parent::tearDown();
    }

    public function testSuperAdminPreviewsAndAppliesImportsWithPasswordAndOnlyOnce(): void
    {
        $sa = $this->user('dimport-sa@example.com', UserRole::SuperAdmin);
        $admin = $this->user('dimport-admin@example.com', UserRole::Admin);
        $client = static::createClient();

        $client->loginUser($admin);
        $client->request('GET', '/yonetim/veri-aktarimlari');
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/yonetim/veri-aktarimlari/tigi', ['_token' => 'x', 'current_password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(403);

        $client->loginUser($sa);
        $page = $client->request('GET', '/yonetim/veri-aktarimlari');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
        self::assertSelectorExists('[data-testid="data-import-tymm-form"]');
        self::assertSelectorExists('[data-testid="data-import-tigi-form"]');
        // Fresh database: no subjects yet, so games and simulations wait for the curriculum.
        self::assertSelectorExists('[data-testid="data-import-interactive-done"]');

        $tymmToken = (string) $page->filter('[data-testid="data-import-tymm-form"] input[name="_token"]')->attr('value');
        $client->request('POST', '/yonetim/veri-aktarimlari/tymm', ['_token' => $tymmToken, 'current_password' => self::PASSWORD, 'plan' => str_repeat('a', 64)]);
        $client->followRedirect();
        self::assertStringContainsString('Plan değişti', (string) $client->getResponse()->getContent());

        $tigiToken = (string) $page->filter('[data-testid="data-import-tigi-form"] input[name="_token"]')->attr('value');
        $client->request('POST', '/yonetim/veri-aktarimlari/tigi', ['_token' => 'bad', 'current_password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/yonetim/veri-aktarimlari/tigi', ['_token' => $tigiToken, 'current_password' => 'yanlis']);
        $client->followRedirect();
        self::assertStringContainsString('Mevcut parolan doğrulanamadı.', (string) $client->getResponse()->getContent());
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM tigi_answers'));

        $client->request('POST', '/yonetim/veri-aktarimlari/tigi', ['_token' => $tigiToken, 'current_password' => self::PASSWORD]);
        self::assertResponseRedirects('/yonetim/veri-aktarimlari', 303);
        $client->followRedirect();
        self::assertStringContainsString('Aktarım tamamlandı', (string) $client->getResponse()->getContent());
        self::assertSelectorExists('[data-testid="data-import-tigi-done"]');
        $answers = $this->rows('SELECT COUNT(*) FROM tigi_answers');
        self::assertGreaterThan(0, $answers);
        self::assertSame(1, $this->rows("SELECT COUNT(*) FROM security_audit_events WHERE action = 'admin_data_import_applied'"));

        // A second run adds nothing.
        $client->request('POST', '/yonetim/veri-aktarimlari/tigi', ['_token' => $tigiToken, 'current_password' => self::PASSWORD]);
        $client->followRedirect();
        self::assertSame($answers, $this->rows('SELECT COUNT(*) FROM tigi_answers'));
    }

    private function purgeTigi(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $c = $em->getConnection();
        $c->executeStatement('DELETE FROM tigi_chips');
        $c->executeStatement('DELETE FROM tigi_answers');
        $c->executeStatement('DELETE FROM tigi_settings');
        self::ensureKernelShutdown();
    }

    private function rows(string $sql): int
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return (int) $em->getConnection()->fetchOne($sql);
    }

    private function user(string $email, UserRole $role): User
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $factory = static::getContainer()->get(UserFactory::class);
        self::assertInstanceOf(UserFactory::class, $factory);
        $initial = $role->isPrivilegedBootstrapRole() ? UserRole::Teacher : $role;
        $user = $factory->createAndPersist($email, self::PASSWORD, 'Veri', 'Aktarim', $initial);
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
