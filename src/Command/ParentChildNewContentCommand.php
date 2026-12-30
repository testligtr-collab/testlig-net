<?php

declare(strict_types=1);

namespace App\Command;

use App\Parent\ChildNewContentNotifier;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * M09-parent-activity: weekly grouped "yeni içerik" notification per parent and child (tests,
 * videos, documents published in the last 7 days for the child's grade). The Monday
 * app:parent:weekly-email job already runs it; this command is for a manual or test run. Running
 * it twice the same week does not notify twice. --dry-run counts without writing.
 */
#[AsCommand(name: 'app:notifications:child-new-content', description: 'Notify parents about new tests, videos and documents for their child\'s grade.')]
final class ParentChildNewContentCommand extends Command
{
    public function __construct(
        private readonly ChildNewContentNotifier $notifier,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Count notifications without writing.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $since = \DateTimeImmutable::createFromInterface($this->clock->now())->modify('-7 days');
        $stats = $this->notifier->run($since, (bool) $input->getOption('dry-run'));
        (new SymfonyStyle($input, $output))->success(\sprintf('grades=%d parents=%d sent=%d skipped=%d', $stats['grades'], $stats['parents'], $stats['sent'], $stats['skipped']));

        return Command::SUCCESS;
    }
}
