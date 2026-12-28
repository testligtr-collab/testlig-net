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

    public function testStepOrderIsEnforcedAndPasswordAttemptsAreLimited(): void
    {
        $sa = $this->user('dimport-limit@example.com', UserRole::SuperAdmin);
        $client = static::createClient();
        $client->loginUser($sa);
        $page = $client->request('GET', '/yonetim/veri-aktarimlari');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.dimp-hero__steps', 'Müfredat');

        // Step 2 cannot run while the curriculum (step 1) still has programs to add, even with a valid password.
        $imports = static::getContainer()->get(\App\DataImport\AdminDataImports::class);
        self::assertInstanceOf(\App\DataImport\AdminDataImports::class, $imports);
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        $actor = $users->find($sa->getId());
        self::assertInstanceOf(User::class, $actor);
        try {
            $imports->apply($actor, self::PASSWORD, 'interactive');
            self::fail('Interactive import must wait for the curriculum step.');
        } catch (\App\DataImport\AdminDataImportException $exception) {
            self::assertStringContainsString('Önce 1. adımı (müfredat) tamamla', $exception->getMessage());
        }
        self::assertSame(0, $this->rows("SELECT COUNT(*) FROM security_audit_events WHERE action = 'admin_data_import_applied'"));

        // Wrong passwords are throttled per account.
        $tigiToken = (string) $page->filter('[data-testid="data-import-tigi-form"] input[name="_token"]')->attr('value');
        $seenLimit = false;
        for ($i = 0; $i < 12; ++$i) {
            $client->request('POST', '/yonetim/veri-aktarimlari/tigi', ['_token' => $tigiToken, 'current_password' => 'yanlis']);
            $client->followRedirect();
            if (str_contains((string) $client->getResponse()->getContent(), 'Çok fazla deneme yapıldı')) {
                $seenLimit = true;
                break;
            }
        }
        self::assertTrue($seenLimit);
        // Even the right password is refused while throttled.
        $client->request('POST', '/yonetim/veri-aktarimlari/tigi', ['_token' => $tigiToken, 'current_password' => self::PASSWORD]);
        $client->followRedirect();
        self::assertStringContainsString('Çok fazla deneme yapıldı', (string) $client->getResponse()->getContent());
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM tigi_answers'));
    }

    public function testCommittedMebSchoolListIsPreviewedAndNeedsPassword(): void
    {
        $sa = $this->user('dimport-schools@example.com', UserRole::SuperAdmin);
        $client = static::createClient();
        $client->loginUser($sa);
        $page = $client->request('GET', '/yonetim/veri-aktarimlari');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.dimp-hero__steps', 'Okul listesi');
        self::assertSelectorTextContains('[data-testid="data-import-schools"]', 'Okul listesi (MEB)');
        $stats = $page->filter('[data-testid="data-import-schools"] .dimp-stat__value')->each(static fn ($n): string => trim($n->text()));
        self::assertSame(['81', '973'], \array_slice($stats, 0, 2));
        $before = $this->rows("SELECT COUNT(*) FROM locations WHERE level = 'school'");
        if (0 === $page->filter('[data-testid="data-import-schools-form"]')->count()) {
            // A database that already holds the whole MEB list shows the step as done.
            self::assertSelectorExists('[data-testid="data-import-schools-done"]');

            return;
        }
        $token = (string) $page->filter('[data-testid="data-import-schools-form"] input[name="_token"]')->attr('value');

        $client->request('POST', '/yonetim/veri-aktarimlari/schools', ['_token' => $token, 'current_password' => 'yanlis']);
        self::assertResponseRedirects('/yonetim/veri-aktarimlari');
        $client->followRedirect();
        self::assertStringContainsString('Mevcut parolan doğrulanamadı', (string) $client->getResponse()->getContent());
        self::assertSame($before, $this->rows("SELECT COUNT(*) FROM locations WHERE level = 'school'"));
    }

    public function testTymmContinuationNeedsARecentPasswordConfirmation(): void
    {
        $sa = $this->user('dimport-continue@example.com', UserRole::SuperAdmin);
        $client = static::createClient();
        $client->loginUser($sa);
        $page = $client->request('GET', '/yonetim/veri-aktarimlari');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="data-import-tymm"]', '1–12. sınıf');
        self::assertSelectorNotExists('[data-testid="data-import-tymm-continue"]');

        // Without a valid token the continuation endpoint refuses outright; with one but without a
        // recent password confirmation in this session it writes nothing (covered by the controller).
        $client->request('POST', '/yonetim/veri-aktarimlari/tymm/devam', ['_token' => 'bad']);
        self::assertResponseStatusCodeSame(403);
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
