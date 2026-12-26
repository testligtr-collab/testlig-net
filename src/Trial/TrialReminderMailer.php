<?php

declare(strict_types=1);

namespace App\Trial;

use App\Entity\User;
use App\Service\ActiveVerifiedUserPolicy;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * M01: one "your trial ends soon" e-mail per trial license, a couple of days before it ends.
 * Run by app:trial:remind (server schedule is a separate, approved deploy change).
 */
final class TrialReminderMailer
{
    public function __construct(
        private readonly TrialMembership $trial,
        private readonly MailerInterface $mailer,
        private readonly UrlGeneratorInterface $urls,
        private readonly ActiveVerifiedUserPolicy $activeUsers,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(MAILER_FROM_EMAIL)%')]
        private readonly string $fromEmail,
        #[Autowire('%env(MAILER_FROM_NAME)%')]
        private readonly string $fromName,
    ) {
    }

    /**
     * @return array{due: int, sent: int, failed: int}
     */
    public function sendDue(bool $dryRun = false): array
    {
        $due = $this->trial->dueReminders();
        $sent = 0;
        $failed = 0;
        foreach ($due as $license) {
            $user = $license->getUser();
            if (!$user instanceof User || !$this->activeUsers->isActiveAndVerified($user)) {
                if (!$dryRun) {
                    $this->trial->markReminded($license);
                }
                continue;
            }
            if ($dryRun) {
                continue;
            }
            try {
                $this->mailer->send((new TemplatedEmail())
                    ->from(new Address($this->fromEmail, $this->fromName))
                    ->to(new Address($user->getEmail()))
                    ->subject('Testlig deneme üyeliğin bitmek üzere')
                    ->htmlTemplate('email/trial_ending.html.twig')
                    ->textTemplate('email/trial_ending.txt.twig')
                    ->context([
                        'first_name' => $user->getFirstName(),
                        'package' => $license->getPackage()->getName(),
                        'ends' => $license->getValidUntil(),
                        'dashboard_url' => $this->urls->generate('app_student_dashboard', [], UrlGeneratorInterface::ABSOLUTE_URL),
                    ]));
                $this->trial->markReminded($license);
                ++$sent;
            } catch (\Throwable $exception) {
                ++$failed;
                $this->logger->warning('trial_reminder_failed', ['exception_class' => $exception::class]);
            }
        }

        return ['due' => \count($due), 'sent' => $sent, 'failed' => $failed];
    }
}
