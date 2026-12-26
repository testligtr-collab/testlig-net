<?php

declare(strict_types=1);

namespace App\Service\Notification;

use App\Entity\User;
use App\Entity\UserEmailDigest;
use App\Entity\UserNotification;
use App\Enum\NotificationType;
use App\Report\StudentMistakeNotebook;
use App\Service\ActiveVerifiedUserPolicy;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * M25 e-posta bildirimi: one short daily e-mail, only for users who turned it on, only when
 * there is something new (unread notifications since the last e-mail, or for students, mistakes
 * whose review time has come). Never more than one e-mail per user per ~day.
 */
final class EmailDigest
{
    public const NOTIFICATION_LIMIT = 10;
    public const BATCH_LIMIT = 500;
    /** Minimum gap between two e-mails to the same user. */
    public const MIN_GAP = '-20 hours';
    /** A first e-mail looks back this far. */
    public const LOOKBACK = '-24 hours';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MailerInterface $mailer,
        private readonly UrlGeneratorInterface $urls,
        private readonly ActiveVerifiedUserPolicy $activeUsers,
        private readonly StudentMistakeNotebook $mistakes,
        private readonly NotificationPreferences $preferences,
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
        return null !== $this->entityManager->find(UserEmailDigest::class, $user->getId());
    }

    public function setSubscribed(User $user, bool $subscribed): void
    {
        $row = $this->entityManager->find(UserEmailDigest::class, $user->getId());
        if ($subscribed && null === $row) {
            $this->entityManager->persist(new UserEmailDigest($user, $this->clock->now()));
        } elseif (!$subscribed && null !== $row) {
            $this->entityManager->remove($row);
        }
        $this->entityManager->flush();
    }

    /**
     * @return array{sent: int, skipped: int, failed: int}
     */
    public function sendDue(bool $dryRun = false): array
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        /** @var list<UserEmailDigest> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('d', 'u')
            ->from(UserEmailDigest::class, 'd')
            ->join('d.user', 'u')
            ->andWhere('d.lastSentAt IS NULL OR d.lastSentAt <= :gap')
            ->setParameter('gap', $now->modify(self::MIN_GAP))
            ->setMaxResults(self::BATCH_LIMIT)
            ->getQuery()
            ->getResult();
        $stats = ['sent' => 0, 'skipped' => 0, 'failed' => 0];
        foreach ($rows as $row) {
            $user = $row->getUser();
            if (!$this->activeUsers->isActiveAndVerified($user)) {
                ++$stats['skipped'];
                continue;
            }
            $content = $this->contentFor($user, $row, $now);
            if ([] === $content['notifications'] && 0 === $content['mistakes_due']) {
                ++$stats['skipped'];
                continue;
            }
            if ($dryRun) {
                ++$stats['sent'];
                continue;
            }
            try {
                $this->mailer->send($this->email($user, $content));
            } catch (\Throwable $exception) {
                ++$stats['failed'];
                $this->logger->warning('email digest failed', ['user_id' => $user->getId()->toRfc4122(), 'error' => $exception::class]);
                continue;
            }
            $row->markSent($now);
            $this->entityManager->flush();
            ++$stats['sent'];
        }

        return $stats;
    }

    /**
     * @return array{notifications: list<array{title: string, body: string}>, unread_total: int, mistakes_due: int}
     */
    public function contentFor(User $user, UserEmailDigest $row, \DateTimeImmutable $now): array
    {
        $since = $row->getLastSentAt() ?? $now->modify(self::LOOKBACK);
        $qb = $this->entityManager->createQueryBuilder()
            ->select('n')
            ->from(UserNotification::class, 'n')
            ->andWhere('n.recipient = :user')
            ->andWhere('n.readAt IS NULL')
            ->andWhere('n.createdAt > :since')
            ->setParameter('user', $user->getId(), 'uuid')
            ->setParameter('since', $since)
            ->orderBy('n.createdAt', 'DESC')
            ->setMaxResults(self::NOTIFICATION_LIMIT + 1);
        $hidden = [];
        foreach ($this->preferences->mutedEmailValues($user) as $value) {
            $type = NotificationType::tryFrom($value);
            if (null !== $type) {
                $hidden[] = $type;
            }
        }
        if ([] !== $hidden) {
            $qb->andWhere('n.type NOT IN (:hiddenTypes)')
                ->setParameter('hiddenTypes', $hidden);
        }
        /** @var list<UserNotification> $fresh */
        $fresh = $qb->getQuery()->getResult();
        $items = [];
        foreach (\array_slice($fresh, 0, self::NOTIFICATION_LIMIT) as $notification) {
            $items[] = ['title' => $notification->getTitle(), 'body' => $notification->getBody()];
        }
        $mistakesDue = 0;
        if (\in_array('ROLE_STUDENT', $user->getRoles(), true)) {
            try {
                $mistakesDue = $this->mistakes->forStudent($user, null, true)['due'];
            } catch (\Throwable) {
                $mistakesDue = 0;
            }
        }

        return ['notifications' => $items, 'unread_total' => \count($fresh), 'mistakes_due' => $mistakesDue];
    }

    /**
     * @param array{notifications: list<array{title: string, body: string}>, unread_total: int, mistakes_due: int} $content
     */
    private function email(User $user, array $content): TemplatedEmail
    {
        return (new TemplatedEmail())
            ->from(new Address($this->fromEmail, $this->fromName))
            ->to(new Address($user->getEmail()))
            ->subject('Testlig günlük özetin')
            ->htmlTemplate('email/notification_digest.html.twig')
            ->textTemplate('email/notification_digest.txt.twig')
            ->context([
                'first_name' => $user->getFirstName(),
                'notifications' => $content['notifications'],
                'more' => $content['unread_total'] > self::NOTIFICATION_LIMIT,
                'mistakes_due' => $content['mistakes_due'],
                'notifications_url' => $this->urls->generate('app_notifications', [], UrlGeneratorInterface::ABSOLUTE_URL),
                'mistakes_url' => $this->urls->generate('app_student_mistakes', ['tekrar' => 1], UrlGeneratorInterface::ABSOLUTE_URL),
                'settings_url' => $this->urls->generate('app_notification_settings', [], UrlGeneratorInterface::ABSOLUTE_URL),
            ]);
    }
}
