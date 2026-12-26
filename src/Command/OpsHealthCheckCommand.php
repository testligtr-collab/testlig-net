<?php

declare(strict_types=1);

namespace App\Command;

use App\Ops\OpsHealthCheck;
use App\Repository\UserRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * X06 gözlemleme: prints the daily server checks; with --notify, e-mails the active SuperAdmins
 * only when something needs attention.
 */
#[AsCommand(name: 'app:ops:health-check', description: 'Yedek, disk, bellek ve veritabanını kontrol eder; sorun varsa süper yöneticiye e-posta gönderir.')]
final class OpsHealthCheckCommand extends Command
{
    public function __construct(
        private readonly OpsHealthCheck $check,
        private readonly UserRepository $users,
        private readonly MailerInterface $mailer,
        #[Autowire('%env(MAILER_FROM_EMAIL)%')]
        private readonly string $fromEmail,
        #[Autowire('%env(MAILER_FROM_NAME)%')]
        private readonly string $fromName,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('notify', null, InputOption::VALUE_NONE, 'Sorun varsa süper yöneticilere e-posta gönder.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $results = $this->check->run();
        foreach ($results as $result) {
            $output->writeln(\sprintf('ops_check=%s result=%s detail=%s', $result['check'], $result['ok'] ? 'ok' : 'problem', $result['detail']));
        }
        $problem = OpsHealthCheck::hasProblem($results);
        if ($problem && $input->getOption('notify')) {
            $lines = [];
            foreach ($results as $result) {
                $lines[] = ($result['ok'] ? '✓ ' : '✗ ').$result['detail'];
            }
            foreach ($this->users->findActiveVerifiedSuperAdmins() as $admin) {
                $this->mailer->send((new Email())
                    ->from(new Address($this->fromEmail, $this->fromName))
                    ->to(new Address($admin->getEmail()))
                    ->subject('Testlig sunucu kontrolü: dikkat gereken bir durum var')
                    ->text("Günlük sunucu kontrolünde sorun bulundu:\n\n".implode("\n", $lines)."\n\nBu e-posta yalnız bir sorun olduğunda gönderilir."));
            }
            $output->writeln('ops_notify=sent');
        }

        return $problem ? Command::FAILURE : Command::SUCCESS;
    }
}
