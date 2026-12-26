<?php

declare(strict_types=1);

namespace App\Service\Notification;

use App\Entity\User;
use App\Entity\UserNotificationMute;
use App\Enum\NotificationType;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * M25 bildirim tercihleri: every type is on until the user turns it off.
 */
final class NotificationPreferences
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
    }

    public function isMuted(User $user, NotificationType $type): bool
    {
        return null !== $this->entityManager->getRepository(UserNotificationMute::class)->findOneBy(['user' => $user, 'type' => $type]);
    }

    /**
     * @return array<string, bool> type value => enabled
     */
    public function forUser(User $user): array
    {
        $enabled = [];
        foreach (NotificationType::cases() as $type) {
            $enabled[$type->value] = true;
        }
        foreach ($this->entityManager->getRepository(UserNotificationMute::class)->findBy(['user' => $user]) as $mute) {
            $enabled[$mute->getType()->value] = false;
        }

        return $enabled;
    }

    /**
     * Types that can reach this user, for the settings page.
     *
     * @return list<NotificationType>
     */
    public function typesFor(User $user): array
    {
        $roles = $user->getRoles();
        if (\in_array('ROLE_STUDENT', $roles, true)) {
            // Başvuru sonucu is always delivered (an account-level decision) and is not a student topic.
            $types = [];
            foreach (NotificationType::cases() as $type) {
                if (NotificationType::ApplicationDecided !== $type) {
                    $types[] = $type;
                }
            }

            return $types;
        }
        if (\in_array('ROLE_TEACHER', $roles, true)) {
            return [NotificationType::AnnouncementPublished, NotificationType::SupportReplied];
        }

        return [NotificationType::SupportReplied];
    }

    /**
     * @param list<string> $enabledValues type values the user left checked; unknown values are ignored.
     *                                    Only the types shown to this user are changed.
     */
    public function save(User $user, array $enabledValues): void
    {
        $repository = $this->entityManager->getRepository(UserNotificationMute::class);
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        foreach ($this->typesFor($user) as $type) {
            $existing = $repository->findOneBy(['user' => $user, 'type' => $type]);
            $wanted = \in_array($type->value, $enabledValues, true);
            if ($wanted && null !== $existing) {
                $this->entityManager->remove($existing);
            } elseif (!$wanted && null === $existing) {
                $this->entityManager->persist(new UserNotificationMute($user, $type, $now));
            }
        }
        $this->entityManager->flush();
    }
}
