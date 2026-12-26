<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Notification\EmailDigest;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * M25: sends the daily e-mail summary to users who turned it on. Safe to run more than once a
 * day: a user gets at most one e-mail per ~20 hours. --dry-run counts without sending.
 */
#[AsCommand(name: 'app:notifications:email-digest', description: 'Send the daily notification e-mail summary to subscribed users.')]
final class NotificationEmailDigestCommand extends Command
{
    public function __construct(private readonly EmailDigest $digest)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Count e-mails without sending.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $stats = $this->digest->sendDue((bool) $input->getOption('dry-run'));
        (new SymfonyStyle($input, $output))->success(\sprintf('sent=%d skipped=%d failed=%d', $stats['sent'], $stats['skipped'], $stats['failed']));

        return Command::SUCCESS;
    }
}
