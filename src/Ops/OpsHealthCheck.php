<?php

declare(strict_types=1);

namespace App\Ops;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * X06 gözlemleme: a small daily look at what usually goes wrong on a small server — the nightly
 * database backup, free disk, free memory and the database connection. Read-only; changes nothing.
 */
final class OpsHealthCheck
{
    /** The nightly backup runs at 04:10; a copy older than this means at least one night failed. */
    public const BACKUP_MAX_AGE_HOURS = 30;
    public const DISK_MIN_FREE_PERCENT = 15;
    public const MEMORY_MIN_AVAILABLE_MB = 48;
    public const SWAP_MAX_USED_PERCENT = 90;

    public function __construct(
        private readonly Connection $connection,
        private readonly ClockInterface $clock,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
        #[Autowire('%kernel.project_dir%/var/backups')]
        private readonly string $defaultBackupDir,
        #[Autowire('%env(default::BACKUP_LOCAL_DIR)%')]
        private readonly ?string $backupDir = null,
        private readonly string $meminfoPath = '/proc/meminfo',
    ) {
    }

    /**
     * @return list<array{check: string, ok: bool, detail: string}>
     */
    public function run(): array
    {
        return [$this->backup(), $this->disk(), $this->memory(), $this->database()];
    }

    /**
     * @param list<array{check: string, ok: bool, detail: string}> $results
     */
    public static function hasProblem(array $results): bool
    {
        foreach ($results as $result) {
            if (!$result['ok']) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{check: string, ok: bool, detail: string}
     */
    private function backup(): array
    {
        $dir = '' !== (string) $this->backupDir ? (string) $this->backupDir : $this->defaultBackupDir;
        $files = glob(rtrim($dir, '/').'/db-*.sql.gz') ?: [];
        $newest = 0;
        foreach ($files as $file) {
            $newest = max($newest, (int) @filemtime($file));
        }
        if (0 === $newest) {
            return ['check' => 'backup', 'ok' => false, 'detail' => 'Sunucuda hiç veritabanı yedeği yok.'];
        }
        $ageHours = (int) floor(($this->clock->now()->getTimestamp() - $newest) / 3600);
        $ok = $ageHours <= self::BACKUP_MAX_AGE_HOURS;
        $status = json_decode((string) @file_get_contents(rtrim($dir, '/').'/offsite-status.json'), true);
        if ($ok && \is_array($status) && \array_key_exists('offsite', $status) && null === $status['offsite']) {
            return ['check' => 'backup', 'ok' => false, 'detail' => 'Son yedek '.$ageHours.' saat önce alındı ama yalnız sunucuda; R2 ya da Bunny\'ye gitmedi.'];
        }

        return ['check' => 'backup', 'ok' => $ok, 'detail' => $ok
            ? 'Son yedek '.$ageHours.' saat önce alındı.'
            : 'Son yedek '.$ageHours.' saat önce alındı; gece yedeği çalışmamış olabilir.'];
    }

    /**
     * @return array{check: string, ok: bool, detail: string}
     */
    private function disk(): array
    {
        $free = @disk_free_space($this->projectDir);
        $total = @disk_total_space($this->projectDir);
        if (false === $free || false === $total || $total <= 0) {
            return ['check' => 'disk', 'ok' => false, 'detail' => 'Disk alanı okunamadı.'];
        }
        $percent = (int) floor($free * 100 / $total);
        $ok = $percent >= self::DISK_MIN_FREE_PERCENT;

        return ['check' => 'disk', 'ok' => $ok, 'detail' => \sprintf('Diskte %%%d boş (%.1f GB).', $percent, $free / 1073741824)];
    }

    /**
     * @return array{check: string, ok: bool, detail: string}
     */
    private function memory(): array
    {
        $raw = @file_get_contents($this->meminfoPath);
        if (!\is_string($raw) || '' === $raw) {
            return ['check' => 'memory', 'ok' => true, 'detail' => 'Bellek bilgisi bu sistemde okunamıyor.'];
        }
        $values = [];
        foreach (['MemAvailable', 'SwapTotal', 'SwapFree'] as $key) {
            $values[$key] = 1 === preg_match('/^'.$key.':\s+(\d+)\s+kB/m', $raw, $match) ? (int) $match[1] : null;
        }
        $availableMb = null === $values['MemAvailable'] ? null : intdiv($values['MemAvailable'], 1024);
        $swapUsed = null !== $values['SwapTotal'] && $values['SwapTotal'] > 0 && null !== $values['SwapFree']
            ? (int) round(($values['SwapTotal'] - $values['SwapFree']) * 100 / $values['SwapTotal'])
            : 0;
        $ok = (null === $availableMb || $availableMb >= self::MEMORY_MIN_AVAILABLE_MB) && $swapUsed <= self::SWAP_MAX_USED_PERCENT;

        return ['check' => 'memory', 'ok' => $ok, 'detail' => \sprintf('Boş bellek %s MB, takas alanı %%%d dolu.', null === $availableMb ? '?' : (string) $availableMb, $swapUsed)];
    }

    /**
     * @return array{check: string, ok: bool, detail: string}
     */
    private function database(): array
    {
        try {
            $this->connection->executeQuery('SELECT 1')->fetchOne();

            return ['check' => 'database', 'ok' => true, 'detail' => 'Veritabanı yanıt veriyor.'];
        } catch (\Throwable) {
            return ['check' => 'database', 'ok' => false, 'detail' => 'Veritabanına bağlanılamadı.'];
        }
    }
}
