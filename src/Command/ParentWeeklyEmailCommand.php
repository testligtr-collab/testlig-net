<?php

declare(strict_types=1);

namespace App\Command;

use App\Parent\ChildNewContentNotifier;
use App\Parent\ParentWeeklyEmailer;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:parent:weekly-email', description: 'Haftalık raporu açan velilere geçen haftanın çalışma özetini e-postayla gönderir.')]
final class ParentWeeklyEmailCommand extends Command
{
    public function __construct(
        private readonly ParentWeeklyEmailer $emailer,
        private readonly ChildNewContentNotifier $newContent,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Yalnız say, e-posta gönderme.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dryRun = (bool) $input->getOption('dry-run');
        // Weekly "çocuğum için yeni içerik" notification rides on this Monday job (no new server schedule).
        $since = \DateTimeImmutable::createFromInterface($this->clock->now())->modify('-7 days');
        $content = $this->newContent->run($since, $dryRun);
        $output->writeln(\sprintf('child_new_content grades=%d parents=%d sent=%d skipped=%d', $content['grades'], $content['parents'], $content['sent'], $content['skipped']));
        $result = $this->emailer->sendDue($dryRun);
        $output->writeln(\sprintf('parent_weekly due=%d sent=%d skipped=%d failed=%d', $result['due'], $result['sent'], $result['skipped'], $result['failed']));

        return 0 === $result['failed'] ? Command::SUCCESS : Command::FAILURE;
    }
}
