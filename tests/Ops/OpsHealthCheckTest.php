<?php

declare(strict_types=1);

namespace App\Tests\Ops;

use App\Ops\OpsHealthCheck;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * X06 gözlemleme: the daily read-only checks flag a stale backup and low memory; the command
 * reports each check and fails when one needs attention.
 */
final class OpsHealthCheckTest extends KernelTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->dir = sys_get_temp_dir().'/testlig-ops-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/backups', 0700, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
        parent::tearDown();
    }

    public function testFreshBackupAndEnoughMemoryAreHealthy(): void
    {
        $clock = new MockClock('2026-12-27 09:00:00');
        touch($this->dir.'/backups/db-2026-12-27.sql.gz', $clock->now()->getTimestamp() - 5 * 3600);
        file_put_contents($this->dir.'/meminfo', "MemTotal: 588000 kB\nMemAvailable: 200000 kB\nSwapTotal: 2097148 kB\nSwapFree: 1000000 kB\n");
        $results = $this->check($clock)->run();

        self::assertFalse(OpsHealthCheck::hasProblem($results), json_encode($results, \JSON_UNESCAPED_UNICODE) ?: '');
        self::assertSame(['backup', 'disk', 'memory', 'database'], array_column($results, 'check'));
        self::assertStringContainsString('5 saat önce', $results[0]['detail']);

        // A fresh copy that stayed on the server only (no R2/Bunny) is still a problem.
        file_put_contents($this->dir.'/backups/offsite-status.json', '{"name":"db-2026-12-27.sql.gz","offsite":null}');
        $local = $this->check($clock)->run();
        self::assertFalse($local[0]['ok']);
        self::assertStringContainsString('yalnız sunucuda', $local[0]['detail']);
        file_put_contents($this->dir.'/backups/offsite-status.json', '{"name":"db-2026-12-27.sql.gz","offsite":"r2"}');
        self::assertTrue($this->check($clock)->run()[0]['ok']);
    }

    public function testStaleOrMissingBackupAndLowMemoryAreProblems(): void
    {
        $clock = new MockClock('2026-12-27 09:00:00');
        $none = $this->check($clock)->run();
        self::assertTrue(OpsHealthCheck::hasProblem($none), 'No backup at all.');
        self::assertStringContainsString('hiç', $none[0]['detail']);

        touch($this->dir.'/backups/db-2026-12-25.sql.gz', $clock->now()->getTimestamp() - 40 * 3600);
        file_put_contents($this->dir.'/meminfo', "MemAvailable: 30000 kB\nSwapTotal: 2097148 kB\nSwapFree: 50000 kB\n");
        $results = $this->check($clock)->run();
        self::assertFalse($results[0]['ok']);
        self::assertStringContainsString('40 saat', $results[0]['detail']);
        self::assertFalse($results[2]['ok']);
        self::assertTrue(OpsHealthCheck::hasProblem($results));
    }

    public function testCommandPrintsEveryCheck(): void
    {
        $tester = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('app:ops:health-check'));
        $tester->execute([]);
        $display = $tester->getDisplay();
        foreach (['backup', 'disk', 'memory', 'database'] as $check) {
            self::assertStringContainsString('ops_check='.$check.' result=', $display);
        }
        self::assertStringContainsString('ops_check=database result=ok', $display);
    }

    private function check(MockClock $clock): OpsHealthCheck
    {
        $connection = static::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return new OpsHealthCheck($connection, $clock, $this->dir, $this->dir.'/backups', null, $this->dir.'/meminfo');
    }
}
