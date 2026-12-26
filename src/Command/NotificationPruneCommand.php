<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\UserNotificationRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * M25: deletes read notifications older than 180 days. Unread rows stay.
 */
#[AsCommand(name: 'app:notifications:prune', description: 'Delete read notifications older than 180 days.')]
final class NotificationPruneCommand extends Command
{
    public const RETENTION_DAYS = 180;

    public function __construct(
        private readonly UserNotificationRepository $notifications,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Count rows without deleting.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $cutoff = \DateTimeImmutable::createFromInterface($this->clock->now())->modify('-'.self::RETENTION_DAYS.' days');
        $dryRun = (bool) $input->getOption('dry-run');
        $count = $dryRun ? $this->notifications->countReadBefore($cutoff) : $this->notifications->pruneReadBefore($cutoff);
        (new SymfonyStyle($input, $output))->success(\sprintf('%s=%d cutoff=%s', $dryRun ? 'would_delete' : 'deleted', $count, $cutoff->format('Y-m-d')));

        return Command::SUCCESS;
    }
}
