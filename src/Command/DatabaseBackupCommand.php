<?php

declare(strict_types=1);

namespace App\Command;

use App\Backup\BunnyBackupStore;
use App\Backup\DatabaseDumper;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * X06 yedekleme: dumps the database, uploads today's copy to Bunny (yedekler/db-YYYY-MM-DD.sql.gz),
 * keeps the last few copies on the server and removes Bunny copies older than the retention window.
 * Never restores and never touches the live database beyond reading it.
 */
#[AsCommand(name: 'app:backup:database', description: 'Back up the database to Bunny storage.')]
final class DatabaseBackupCommand extends Command
{
    public const BUNNY_KEEP_DAYS = 30;
    public const LOCAL_KEEP = 7;

    public function __construct(
        private readonly DatabaseDumper $dumper,
        private readonly BunnyBackupStore $store,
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
        if (!$this->store->isReady()) {
            $output->writeln('backup=failed reason=bunny_not_configured');

            return Command::FAILURE;
        }
        if ((bool) $input->getOption('dry-run')) {
            $output->writeln('backup=dry_run name='.$name);

            return Command::SUCCESS;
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
            $this->store->upload($path, $name);
        } catch (\Throwable $exception) {
            $output->writeln('backup=failed reason='.str_replace(' ', '_', mb_substr($exception->getMessage(), 0, 120)));

            return Command::FAILURE;
        }
        $old = [];
        for ($i = self::BUNNY_KEEP_DAYS; $i < self::BUNNY_KEEP_DAYS + 7; ++$i) {
            $old[] = $today->modify('-'.$i.' days');
        }
        $deleted = $this->store->deleteDays($old);
        $this->pruneLocal($dir);
        $output->writeln(\sprintf('backup=ok name=%s bytes=%d bunny_deleted=%d', $name, $bytes, $deleted));

        return Command::SUCCESS;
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
