<?php

declare(strict_types=1);

namespace App\Command;

use App\Backup\BunnyBackupStore;
use App\Backup\DatabaseDumper;
use App\Backup\OffsiteBackupStore;
use App\Backup\OffsiteBackupStoreSelector;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * X06 yedekleme: dumps the database, keeps the last few copies on the server and uploads today's copy
 * to the offsite store (R2 when set up, else Bunny; yedekler/db-YYYY-MM-DD.sql.gz), removing offsite
 * copies older than the retention window. Without an offsite store the copy still stays on the server
 * and the run exits non-zero with backup=local_only, so the health check keeps warning.
 * Never restores and never touches the live database beyond reading it.
 */
#[AsCommand(name: 'app:backup:database', description: 'Back up the database to the server and to R2 or Bunny storage.')]
final class DatabaseBackupCommand extends Command
{
    public const BUNNY_KEEP_DAYS = 30;
    public const STATUS_FILE = 'offsite-status.json';
    public const LOCAL_KEEP = 7;

    public function __construct(
        private readonly DatabaseDumper $dumper,
        private readonly OffsiteBackupStoreSelector|OffsiteBackupStore $store,
        private readonly ClockInterface $clock,
        #[Autowire('%kernel.project_dir%/var/backups')]
        private readonly string $defaultLocalDir,
        #[Autowire('%env(default::BACKUP_LOCAL_DIR)%')]
        private readonly ?string $localDir = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only check the settings; do not dump or upload.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $today = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('Europe/Istanbul'));
        $name = BunnyBackupStore::nameFor($today);
        $store = $this->store instanceof OffsiteBackupStoreSelector ? $this->store->select() : ($this->store->isReady() ? $this->store : null);
        if ((bool) $input->getOption('dry-run')) {
            $output->writeln('backup=dry_run name='.$name.' store='.($store?->label() ?? 'none'));

            return null === $store ? Command::FAILURE : Command::SUCCESS;
        }
        $dir = '' !== (string) $this->localDir ? (string) $this->localDir : $this->defaultLocalDir;
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            $output->writeln('backup=failed reason=local_dir');

            return Command::FAILURE;
        }
        $path = rtrim($dir, '/').'/'.$name;
        try {
            $bytes = $this->dumper->dumpTo($path);
            @chmod($path, 0600);
        } catch (\Throwable $exception) {
            $output->writeln('backup=failed reason='.str_replace(' ', '_', mb_substr($exception->getMessage(), 0, 120)));

            return Command::FAILURE;
        }
        $this->pruneLocal($dir);
        if (null === $store) {
            $this->writeStatus($dir, $name, null);
            $output->writeln(\sprintf('backup=local_only name=%s bytes=%d reason=no_offsite_store', $name, $bytes));

            return Command::FAILURE;
        }
        try {
            $store->upload($path, $name);
        } catch (\Throwable $exception) {
            $this->writeStatus($dir, $name, null);
            $output->writeln('backup=failed reason='.str_replace(' ', '_', mb_substr($exception->getMessage(), 0, 120)));

            return Command::FAILURE;
        }
        $old = [];
        for ($i = self::BUNNY_KEEP_DAYS; $i < self::BUNNY_KEEP_DAYS + 7; ++$i) {
            $old[] = $today->modify('-'.$i.' days');
        }
        $deleted = $store->deleteDays($old);
        $this->writeStatus($dir, $name, $store->label());
        $output->writeln(\sprintf('backup=ok name=%s bytes=%d store=%s %s_deleted=%d', $name, $bytes, $store->label(), $store->label(), $deleted));

        return Command::SUCCESS;
    }

    /** Read by the health check: did the newest backup also reach an offsite store? */
    private function writeStatus(string $dir, string $name, ?string $store): void
    {
        @file_put_contents(rtrim($dir, '/').'/'.self::STATUS_FILE, (string) json_encode(['name' => $name, 'offsite' => $store], \JSON_THROW_ON_ERROR));
    }

    private function pruneLocal(string $dir): void
    {
        $files = glob(rtrim($dir, '/').'/db-*.sql.gz') ?: [];
        sort($files);
        foreach (\array_slice($files, 0, max(0, \count($files) - self::LOCAL_KEEP)) as $file) {
            @unlink($file);
        }
    }
}
