<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\User;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\TigiAnswerRepository;
use App\Repository\TigiChipRepository;
use App\Repository\TigiSettingRepository;
use App\Repository\UserRepository;
use App\Service\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class TigiSeedCommandTest extends KernelTestCase
{
    protected function tearDown(): void
    {
        $this->purge();
        parent::tearDown();
    }

    public function testDryRunReportsTheCommittedFileAndDoesNotWrite(): void
    {
        self::bootKernel();
        $this->purge();
        $tester = $this->tester();
        $tester->execute([]);
        $display = $tester->getDisplay();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $display);
        self::assertStringContainsString('yanit_eklenecek: 97', $display);
        self::assertStringContainsString('cip_eklenecek: 25', $display);
        self::assertStringContainsString('ayar_eklenecek: 1', $display);
        self::assertStringContainsString('onay_bekleyen: 33', $display);
        self::assertStringContainsString('dry-run: veritabanina yazilmadi', $display);
        self::assertSame(0, $this->answers()->countAll());
        self::assertSame(0, $this->chips()->countAll());
        self::assertNull($this->settings()->findCurrent());
    }

    public function testApplyInsertsMissingRowsAndDoesNotOverwriteExistingIds(): void
    {
        self::bootKernel();
        $this->purge();
        $this->superAdmin('g85_seed@example.com');

        $tester = $this->tester();
        $tester->execute([
            '--apply' => true,
            '--actor-email' => 'g85_seed@example.com',
        ]);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('yanit_eklenecek: 97', $tester->getDisplay());
        self::assertSame(97, $this->answers()->countAll());
        self::assertSame(25, $this->chips()->countAll());
        $setting = $this->settings()->findCurrent();
        self::assertNotNull($setting);
        self::assertTrue($setting->isEnabled());

        $answer = $this->answers()->findOneBySourceId('nedir');
        self::assertNotNull($answer);
        $original = $answer->getAnswer();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $em->getConnection()->executeStatement(
            'UPDATE tigi_answers SET answer = ? WHERE source_id = ?',
            ['Elle değiştirildi', 'nedir'],
        );
        $em->clear();

        $tester->execute([
            '--apply' => true,
            '--actor-email' => 'g85_seed@example.com',
        ]);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('yanit_eklenecek: 0', $tester->getDisplay());
        self::assertStringContainsString('yanit_atlanan: 97', $tester->getDisplay());
        self::assertSame(97, $this->answers()->countAll());
        $kept = $this->answers()->findOneBySourceId('nedir');
        self::assertNotNull($kept);
        self::assertSame('Elle değiştirildi', $kept->getAnswer());
        self::assertNotSame($original, $kept->getAnswer());
    }

    public function testApplyRequiresSuperAdminActor(): void
    {
        self::bootKernel();
        $this->purge();
        $tester = $this->tester();
        $tester->execute(['--apply' => true]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('--actor-email is required for --apply.', $tester->getDisplay());
        self::assertSame(0, $this->answers()->countAll());
    }

    private function tester(): CommandTester
    {
        $kernel = self::$kernel;
        self::assertNotNull($kernel);
        $application = new Application($kernel);
        $command = $application->find('app:tigi:seed');

        return new CommandTester($command);
    }

    private function superAdmin(string $email): User
    {
        $factory = static::getContainer()->get(UserFactory::class);
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserFactory::class, $factory);
        self::assertInstanceOf(UserRepository::class, $users);
        $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', 'Ada', 'Yilmaz', UserRole::Student);
        $user->addGlobalRole(UserRole::SuperAdmin);
        $user->markEmailVerified(new \DateTimeImmutable('now'));
        $user->transitionTo(UserStatus::Active);
        $users->save($user);

        return $user;
    }

    private function answers(): TigiAnswerRepository
    {
        $repository = static::getContainer()->get(TigiAnswerRepository::class);
        self::assertInstanceOf(TigiAnswerRepository::class, $repository);

        return $repository;
    }

    private function chips(): TigiChipRepository
    {
        $repository = static::getContainer()->get(TigiChipRepository::class);
        self::assertInstanceOf(TigiChipRepository::class, $repository);

        return $repository;
    }

    private function settings(): TigiSettingRepository
    {
        $repository = static::getContainer()->get(TigiSettingRepository::class);
        self::assertInstanceOf(TigiSettingRepository::class, $repository);

        return $repository;
    }

    private function purge(): void
    {
        if (!self::$booted) {
            self::bootKernel();
        }
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $connection = $em->getConnection();
        $schema = $connection->createSchemaManager();
        if ($schema->tablesExist(['tigi_answers', 'tigi_chips', 'tigi_settings'])) {
            $connection->executeStatement('DELETE FROM tigi_answers');
            $connection->executeStatement('DELETE FROM tigi_chips');
            $connection->executeStatement('DELETE FROM tigi_settings');
        }
        $connection->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'g85_%@example.com'");
        $em->clear();
    }
}
