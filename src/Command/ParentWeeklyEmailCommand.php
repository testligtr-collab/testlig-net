<?php

declare(strict_types=1);

namespace App\Command;

use App\Parent\ParentWeeklyEmailer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:parent:weekly-email', description: 'Haftalık raporu açan velilere geçen haftanın çalışma özetini e-postayla gönderir.')]
final class ParentWeeklyEmailCommand extends Command
{
    public function __construct(private readonly ParentWeeklyEmailer $emailer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Yalnız say, e-posta gönderme.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $result = $this->emailer->sendDue((bool) $input->getOption('dry-run'));
        $output->writeln(\sprintf('parent_weekly due=%d sent=%d skipped=%d failed=%d', $result['due'], $result['sent'], $result['skipped'], $result['failed']));

        return 0 === $result['failed'] ? Command::SUCCESS : Command::FAILURE;
    }
}
