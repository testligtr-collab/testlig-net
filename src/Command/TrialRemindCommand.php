<?php

declare(strict_types=1);

namespace App\Command;

use App\Trial\TrialReminderMailer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:trial:remind', description: 'Deneme üyeliği bitmek üzere olan öğrencilere bir kez hatırlatma e-postası gönderir.')]
final class TrialRemindCommand extends Command
{
    public function __construct(private readonly TrialReminderMailer $mailer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Yalnız say, e-posta gönderme.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $result = $this->mailer->sendDue((bool) $input->getOption('dry-run'));
        $output->writeln(\sprintf('trial_reminder due=%d sent=%d failed=%d', $result['due'], $result['sent'], $result['failed']));

        return 0 === $result['failed'] ? Command::SUCCESS : Command::FAILURE;
    }
}
