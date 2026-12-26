<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\User;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\UserRepository;
use App\Service\SubjectManager;
use App\Service\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class InteractiveImportCommandTest extends KernelTestCase
{
    protected function tearDown(): void
    {
        $this->purge();
        parent::tearDown();
    }

    public function testDryRunCountsCommittedCatalogAndDoesNotWrite(): void
    {
        self::bootKernel();
        $this->purge();
        $before = $this->contentCount();
        $tester = $this->tester();
        $tester->execute([
            '--source' => 'resources/interactive/catalog',
            '--dry-run' => true,
        ]);
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $display = $tester->getDisplay();
        self::assertStringContainsString('oyun: 434', $display);
        self::assertStringContainsString('simulasyon: 67', $display);
        self::assertStringContainsString('gorev: 369', $display);
        self::assertStringContainsString('dry-run: veritabanina yazilmadi', $display);
        self::assertSame($before, $this->contentCount());
    }

    public function testApplyIsIdempotentForTheSamePackageKey(): void
    {
        self::bootKernel();
        $this->purge();
        $actor = $this->superAdmin('g81_import@example.com');
        $subjects = static::getContainer()->get(SubjectManager::class);
        self::assertInstanceOf(SubjectManager::class, $subjects);
        $existing = static::getContainer()->get(\App\Repository\SubjectRepository::class);
        self::assertInstanceOf(\App\Repository\SubjectRepository::class, $existing);
        if (null === $existing->findOneByCode('g81_imp_mat')) {
            $subjects->create($actor, 'g81_imp_mat', 'Matematik G81', 'g81_subject');
        }

        $source = sys_get_temp_dir().\DIRECTORY_SEPARATOR.'g81-interactive-'.bin2hex(random_bytes(4));
        mkdir($source.\DIRECTORY_SEPARATOR.'icerik'.\DIRECTORY_SEPARATOR.'sinif-3', 0777, true);
        mkdir($source.\DIRECTORY_SEPARATOR.'icerik'.\DIRECTORY_SEPARATOR.'sinif-4', 0777, true);
        mkdir($source.\DIRECTORY_SEPARATOR.'icerik'.\DIRECTORY_SEPARATOR.'simgorev'.\DIRECTORY_SEPARATOR.'sinif-3', 0777, true);
        mkdir($source.\DIRECTORY_SEPARATOR.'simulasyonlar'.\DIRECTORY_SEPARATOR.'kesir-pizza', 0777, true);
        file_put_contents(
            $source.\DIRECTORY_SEPARATOR.'icerik'.\DIRECTORY_SEPARATOR.'sinif-3'.\DIRECTORY_SEPARATOR.'ornek.json',
            json_encode(['sablon' => 'balon', 'veri' => ['title' => 'Örnek balon', 'subject' => 'Matematik G81']], \JSON_UNESCAPED_UNICODE),
        );
        // Same title in another grade: platform slugs must stay unique, so the grade is appended.
        file_put_contents(
            $source.\DIRECTORY_SEPARATOR.'icerik'.\DIRECTORY_SEPARATOR.'sinif-4'.\DIRECTORY_SEPARATOR.'ornek.json',
            json_encode(['sablon' => 'balon', 'veri' => ['title' => 'Örnek balon', 'subject' => 'Matematik G81']], \JSON_UNESCAPED_UNICODE),
        );
        $simulationHtml = (string) file_get_contents(\dirname(__DIR__, 2).'/resources/interactive/engines/sim/kesir-pizza.html');
        $simulationHtml = str_replace('· Matematik —', '· Matematik G81 —', $simulationHtml);
        file_put_contents(
            $source.\DIRECTORY_SEPARATOR.'simulasyonlar'.\DIRECTORY_SEPARATOR.'kesir-pizza'.\DIRECTORY_SEPARATOR.'index.html',
            $simulationHtml,
        );
        file_put_contents(
            $source.\DIRECTORY_SEPARATOR.'icerik'.\DIRECTORY_SEPARATOR.'simgorev'.\DIRECTORY_SEPARATOR.'sinif-3'.\DIRECTORY_SEPARATOR.'ornek-gorev.json',
            json_encode(['simulasyon' => 'kesir-pizza', 'gorev' => ['key' => 'ornek-gorev', 'title' => 'Örnek görev', 'q' => '1/2', 'a' => ['1/2']]], \JSON_UNESCAPED_UNICODE),
        );

        $tester = $this->tester();
        $tester->execute([
            '--source' => $source,
            '--apply' => true,
            '--actor-email' => 'g81_import@example.com',
        ]);
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('olusturulan: 4', $tester->getDisplay());
        self::assertStringContainsString('eslesmeyen ders: yok', $tester->getDisplay());

        $tester->execute([
            '--source' => $source,
            '--apply' => true,
            '--actor-email' => 'g81_import@example.com',
        ]);
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('olusturulan: 0', $tester->getDisplay());
        self::assertStringContainsString('atlanan: 4', $tester->getDisplay());
        self::assertSame(4, $this->importedCount());
    }

    private function tester(): CommandTester
    {
        $kernel = self::$kernel;
        self::assertNotNull($kernel);
        $application = new Application($kernel);
        $command = $application->find('app:interactive:import');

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

    private function contentCount(): int
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM learning_contents');
    }

    private function importedCount(): int
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return (int) $em->getConnection()->fetchOne("SELECT COUNT(*) FROM learning_content_revisions WHERE source_reference LIKE 'game:sinif-3:ornek' OR source_reference LIKE 'game:sinif-4:ornek' OR source_reference LIKE 'sim:kesir-pizza' OR source_reference LIKE 'task:ornek-gorev'");
    }

    private function purge(): void
    {
        if (!self::$booted) {
            self::bootKernel();
        }
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $connection = $em->getConnection();
        $connection->executeStatement("DELETE FROM learning_contents WHERE code LIKE 'ig%' OR code LIKE 'g81%'");
        $connection->executeStatement("DELETE FROM subjects WHERE code LIKE 'g81%'");
        $connection->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'g81_%@example.com'");
        $em->clear();
    }
}
