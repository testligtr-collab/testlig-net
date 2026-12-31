<?php

declare(strict_types=1);

namespace App\Command;

use App\Backup\BunnyBackupStore;
use App\Backup\OffsiteBackupStore;
use App\Backup\OffsiteBackupStoreSelector;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * X06 geri yükleme sınaması: downloads the newest Bunny backup (today, else up to 3 days back) to a
 * temporary file and checks that it is a complete dump that could be restored: valid gzip, the core
 * tables are created and filled statements are present, and the dump-completed footer is there.
 * Reads only; it never imports into any database and deletes the temporary file at the end.
 */
#[AsCommand(name: 'app:backup:verify', description: 'Check that the newest database backup in Bunny is complete and restorable.')]
final class DatabaseBackupVerifyCommand extends Command
{
    private const REQUIRED_TABLES = ['users', 'doctrine_migration_versions', 'assessments', 'student_profiles'];

    public function __construct(
        private readonly OffsiteBackupStoreSelector|OffsiteBackupStore $store,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $store = $this->store instanceof OffsiteBackupStoreSelector ? $this->store->select() : ($this->store->isReady() ? $this->store : null);
        if (null === $store) {
            $output->writeln('verify=failed reason=no_offsite_store');

            return Command::FAILURE;
        }
        $today = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('Europe/Istanbul'));
        $path = sys_get_temp_dir().'/testlig-verify-'.bin2hex(random_bytes(6)).'.sql.gz';
        try {
            $name = null;
            for ($i = 0; $i <= 3; ++$i) {
                $candidate = BunnyBackupStore::nameFor($today->modify('-'.$i.' days'));
                if ($store->download($candidate, $path)) {
                    $name = $candidate;
                    break;
                }
            }
            if (null === $name) {
                $output->writeln('verify=failed reason=no_recent_backup');

                return Command::FAILURE;
            }
            $problems = $this->check($path);
            if ([] !== $problems) {
                $output->writeln('verify=failed name='.$name.' reason='.implode(',', $problems));

                return Command::FAILURE;
            }
            $output->writeln(\sprintf('verify=ok name=%s bytes=%d store=%s', $name, (int) filesize($path), $store->label()));

            return Command::SUCCESS;
        } catch (\Throwable $exception) {
            $output->writeln('verify=failed reason='.str_replace(' ', '_', mb_substr($exception->getMessage(), 0, 120)));

            return Command::FAILURE;
        } finally {
            @unlink($path);
        }
    }

    /**
     * @return list<string>
     */
    private function check(string $path): array
    {
        $gz = gzopen($path, 'rb');
        if (false === $gz) {
            return ['not_gzip'];
        }
        $created = [];
        $inserts = 0;
        $tail = '';
        $carry = '';
        try {
            while (!gzeof($gz)) {
                $chunk = gzread($gz, 1 << 20);
                if (false === $chunk) {
                    return ['corrupt_gzip'];
                }
                $text = $carry.$chunk;
                if (preg_match_all('/CREATE TABLE `([a-z0-9_]+)`/', $text, $m)) {
                    foreach ($m[1] as $table) {
                        $created[$table] = true;
                    }
                }
                $inserts += substr_count($text, 'INSERT INTO `');
                $carry = substr($text, -200);
                $tail = substr($tail.$chunk, -500);
            }
        } finally {
            gzclose($gz);
        }
        $problems = [];
        foreach (self::REQUIRED_TABLES as $table) {
            if (!isset($created[$table])) {
                $problems[] = 'missing_table_'.$table;
            }
        }
        if (0 === $inserts) {
            $problems[] = 'no_data';
        }
        if (!str_contains($tail, 'Dump completed')) {
            $problems[] = 'incomplete_dump';
        }

        return $problems;
    }
}
