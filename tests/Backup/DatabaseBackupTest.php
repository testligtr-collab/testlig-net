<?php

declare(strict_types=1);

namespace App\Tests\Backup;

use App\Backup\BunnyBackupStore;
use App\Backup\DatabaseDumper;
use App\Command\DatabaseBackupCommand;
use App\LearningContent\Document\BunnyStorageConfiguration;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Process\ExecutableFinder;

final class DatabaseBackupTest extends KernelTestCase
{
    public function testDumperWritesAGzipSqlDumpOfTheDatabase(): void
    {
        if (null === (new ExecutableFinder())->find('mariadb-dump') && null === (new ExecutableFinder())->find('mysqldump')) {
            self::markTestSkipped('No dump client on this machine.');
        }
        self::bootKernel();
        $connection = static::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $path = sys_get_temp_dir().'/testlig-backup-'.bin2hex(random_bytes(4)).'.sql.gz';
        try {
            $bytes = (new DatabaseDumper($connection))->dumpTo($path);
            self::assertGreaterThan(0, $bytes);
            $sql = (string) gzdecode((string) file_get_contents($path));
            self::assertStringContainsString('CREATE TABLE `users`', $sql);
        } finally {
            @unlink($path);
        }
    }

    public function testCommandUploadsTodaysCopyPrunesOldOnesAndReportsFailure(): void
    {
        $dir = sys_get_temp_dir().'/testlig-backups-'.bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        for ($i = 1; $i <= 9; ++$i) {
            touch($dir.'/db-2026-12-'.str_pad((string) $i, 2, '0', \STR_PAD_LEFT).'.sql.gz');
        }
        $requests = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = $method.' '.$url.' '.(($options['normalized_headers']['accesskey'][0] ?? '') !== '' ? 'key' : 'nokey');

            return new MockResponse('', ['http_code' => 'PUT' === $method ? 201 : ('DELETE' === $method && str_contains($url, '2026-11-25') ? 200 : 404)]);
        });
        $store = new BunnyBackupStore($client, new BunnyStorageConfiguration('testlig', 'secret-key', BunnyStorageConfiguration::ENDPOINT));
        $dumper = new class extends DatabaseDumper {
            public function __construct()
            {
            }

            public function dumpTo(string $gzipPath): int
            {
                file_put_contents($gzipPath, (string) gzencode('-- dump'));

                return (int) filesize($gzipPath);
            }
        };
        $clock = new MockClock(new \DateTimeImmutable('2026-12-25 00:30:00 UTC'));
        $tester = new CommandTester(new DatabaseBackupCommand($dumper, $store, $clock, $dir, null));
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('backup=ok name=db-2026-12-25.sql.gz', $tester->getDisplay());
        self::assertStringContainsString('bunny_deleted=1', $tester->getDisplay());
        self::assertSame('PUT https://storage.bunnycdn.com/testlig/yedekler/db-2026-12-25.sql.gz key', $requests[0]);
        self::assertStringContainsString('DELETE https://storage.bunnycdn.com/testlig/yedekler/db-2026-11-25.sql.gz', $requests[1]);
        $left = glob($dir.'/db-*.sql.gz') ?: [];
        self::assertCount(DatabaseBackupCommand::LOCAL_KEEP, $left);
        self::assertContains($dir.'/db-2026-12-25.sql.gz', $left);
        array_map('unlink', $left);
        rmdir($dir);

        $failing = new BunnyBackupStore(new MockHttpClient(new MockResponse('', ['http_code' => 401])), new BunnyStorageConfiguration('testlig', 'secret-key', BunnyStorageConfiguration::ENDPOINT));
        $tester = new CommandTester(new DatabaseBackupCommand($dumper, $failing, $clock, $dir, null));
        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString('backup=failed', $tester->getDisplay());
        self::assertStringNotContainsString('secret-key', $tester->getDisplay());
        array_map('unlink', glob($dir.'/*') ?: []);
        @rmdir($dir);

        $unconfigured = new BunnyBackupStore(new MockHttpClient(), new BunnyStorageConfiguration('', '', BunnyStorageConfiguration::ENDPOINT));
        $tester = new CommandTester(new DatabaseBackupCommand($dumper, $unconfigured, $clock, $dir, null));
        self::assertSame(1, $tester->execute(['--dry-run' => true]));
        self::assertStringContainsString('reason=bunny_not_configured', $tester->getDisplay());
    }

    public function testVerifyAcceptsACompleteDumpAndRejectsABrokenOne(): void
    {
        $good = (string) gzencode("-- MariaDB dump\nCREATE TABLE `users` (id int);\nCREATE TABLE `doctrine_migration_versions` (v int);\nCREATE TABLE `assessments` (id int);\nCREATE TABLE `student_profiles` (id int);\nINSERT INTO `users` VALUES (1);\n-- Dump completed on 2026-12-25 04:10:01\n");
        $broken = (string) gzencode("CREATE TABLE `users` (id int);\nINSERT INTO `users` VALUES (1);\n");
        $clock = new MockClock(new \DateTimeImmutable('2026-12-25 05:00:00 UTC'));
        $config = new BunnyStorageConfiguration('testlig', 'secret-key', BunnyStorageConfiguration::ENDPOINT);

        $store = new BunnyBackupStore(new MockHttpClient(static fn (string $method, string $url): MockResponse => str_contains($url, 'db-2026-12-24')
            ? new MockResponse($good, ['http_code' => 200])
            : new MockResponse('', ['http_code' => 404])), $config);
        $tester = new CommandTester(new \App\Command\DatabaseBackupVerifyCommand($store, $clock));
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('verify=ok name=db-2026-12-24.sql.gz', $tester->getDisplay());

        $store = new BunnyBackupStore(new MockHttpClient(static fn (): MockResponse => new MockResponse($broken, ['http_code' => 200])), $config);
        $tester = new CommandTester(new \App\Command\DatabaseBackupVerifyCommand($store, $clock));
        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString('missing_table_assessments', $tester->getDisplay());
        self::assertStringContainsString('incomplete_dump', $tester->getDisplay());

        $store = new BunnyBackupStore(new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['http_code' => 404])), $config);
        $tester = new CommandTester(new \App\Command\DatabaseBackupVerifyCommand($store, $clock));
        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString('reason=no_recent_backup', $tester->getDisplay());
        self::assertSame([], glob(sys_get_temp_dir().'/testlig-verify-*') ?: [], 'The temporary download is removed.');
    }
}
