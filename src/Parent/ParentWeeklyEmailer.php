<?php

declare(strict_types=1);

namespace App\Parent;

use App\Entity\ParentWeeklyEmail;
use App\Entity\User;
use App\Report\ParentWeeklyReport;
use App\Service\ActiveVerifiedUserPolicy;
use App\Service\ParentLinkQuery;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * M09 veli haftalık e-postası: once a week (run on Monday), each parent who opted in gets last
 * week's study summary of each verified linked child — the same numbers as /veli/cocuk/{ref}/haftalik.
 * Off unless the parent turns it on in the notification settings.
 */
final class ParentWeeklyEmailer
{
    public const ZONE = 'Europe/Istanbul';
    public const BATCH_LIMIT = 500;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ParentLinkQuery $links,
        private readonly ParentWeeklyReport $reports,
        private readonly ActiveVerifiedUserPolicy $activeUsers,
        private readonly MailerInterface $mailer,
        private readonly UrlGeneratorInterface $urls,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(MAILER_FROM_EMAIL)%')]
        private readonly string $fromEmail,
        #[Autowire('%env(MAILER_FROM_NAME)%')]
        private readonly string $fromName,
    ) {
    }

    public function isSubscribed(User $user): bool
    {
        return null !== $this->entityManager->find(ParentWeeklyEmail::class, $user->getId());
    }

    public function setSubscribed(User $user, bool $subscribed): void
    {
        if (!\in_array('ROLE_PARENT', $user->getRoles(), true)) {
            return;
        }
        $row = $this->entityManager->find(ParentWeeklyEmail::class, $user->getId());
        if ($subscribed && !$row instanceof ParentWeeklyEmail) {
            $row = new ParentWeeklyEmail($user, \DateTimeImmutable::createFromInterface($this->clock->now()));
            // Start with the week that is about to end, so the first e-mail is the next one.
            $row->markSent($this->lastMonday());
            $this->entityManager->persist($row);
            $this->entityManager->flush();
        } elseif (!$subscribed && $row instanceof ParentWeeklyEmail) {
            $this->entityManager->remove($row);
            $this->entityManager->flush();
        }
    }

    /**
     * @return array{due: int, sent: int, skipped: int, failed: int}
     */
    public function sendDue(bool $dryRun = false): array
    {
        $monday = $this->lastMonday();
        /** @var list<ParentWeeklyEmail> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('w', 'u')
            ->from(ParentWeeklyEmail::class, 'w')
            ->innerJoin('w.user', 'u')
            ->where('w.lastWeek IS NULL OR w.lastWeek < :monday')
            ->setParameter('monday', $monday, 'date_immutable')
            ->setMaxResults(self::BATCH_LIMIT)
            ->getQuery()
            ->getResult();
        $sent = 0;
        $skipped = 0;
        $failed = 0;
        foreach ($rows as $row) {
            $parent = $row->getUser();
            $children = $this->activeUsers->isActiveAndVerified($parent) && \in_array('ROLE_PARENT', $parent->getRoles(), true)
                ? $this->childSummaries($parent, $monday)
                : [];
            if ([] === $children) {
                ++$skipped;
                if (!$dryRun) {
                    $row->markSent($monday);
                    $this->entityManager->flush();
                }
                continue;
            }
            if ($dryRun) {
                continue;
            }
            try {
                $this->mailer->send($this->email($parent, $children, $monday));
                $row->markSent($monday);
                $this->entityManager->flush();
                ++$sent;
            } catch (\Throwable $exception) {
                ++$failed;
                $this->logger->warning('parent_weekly_email_failed', ['exception_class' => $exception::class]);
            }
        }

        return ['due' => \count($rows), 'sent' => $sent, 'skipped' => $skipped, 'failed' => $failed];
    }

    /**
     * Monday (00:00, Europe/Istanbul) of the last full week.
     */
    public function lastMonday(): \DateTimeImmutable
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone(self::ZONE));
        $thisMonday = $now->setTime(0, 0)->modify('-'.((int) $now->format('N') - 1).' days');

        return $thisMonday->modify('-7 days');
    }

    /**
     * @return list<array{name: string, url: string, report: array<string, mixed>}>
     */
    private function childSummaries(User $parent, \DateTimeImmutable $monday): array
    {
        $out = [];
        foreach ($this->links->childrenForParent($parent) as $child) {
            $student = $this->links->studentForParent($parent, $child->reference);
            if (!$student instanceof User) {
                continue;
            }
            $out[] = [
                'name' => $child->displayName,
                'url' => $this->urls->generate('app_parent_child_weekly', ['reference' => $child->reference, 'hafta' => $monday->format('Y-m-d')], UrlGeneratorInterface::ABSOLUTE_URL),
                'report' => $this->reports->forStudent($student->getId(), $monday->format('Y-m-d')),
            ];
        }

        return $out;
    }

    /**
     * @param list<array{name: string, url: string, report: array<string, mixed>}> $children
     */
    private function email(User $parent, array $children, \DateTimeImmutable $monday): TemplatedEmail
    {
        return (new TemplatedEmail())
            ->from(new Address($this->fromEmail, $this->fromName))
            ->to(new Address($parent->getEmail()))
            ->subject('Testlig haftalık çalışma raporu')
            ->htmlTemplate('email/parent_weekly.html.twig')
            ->textTemplate('email/parent_weekly.txt.twig')
            ->context([
                'first_name' => $parent->getFirstName(),
                'week_label' => $monday->format('d.m.Y').' – '.$monday->modify('+6 days')->format('d.m.Y'),
                'children' => $children,
                'settings_url' => $this->urls->generate('app_notification_settings', [], UrlGeneratorInterface::ABSOLUTE_URL),
            ]);
    }
}
