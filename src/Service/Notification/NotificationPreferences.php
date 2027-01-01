<?php

declare(strict_types=1);

namespace App\Service\Notification;

use App\Entity\User;
use App\Entity\UserNotificationEmailMute;
use App\Entity\UserNotificationMute;
use App\Enum\NotificationType;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * M25 bildirim tercihleri: every type is on until the user turns it off.
 * In-app and e-mail channels are stored separately.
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
        if (NotificationType::ApplicationDecided === $type) {
            return false;
        }

        return null !== $this->entityManager->getRepository(UserNotificationMute::class)->findOneBy(['user' => $user, 'type' => $type]);
    }

    public function isEmailMuted(User $user, NotificationType $type): bool
    {
        if (NotificationType::ApplicationDecided === $type) {
            return false;
        }

        return null !== $this->entityManager->getRepository(UserNotificationEmailMute::class)->findOneBy(['user' => $user, 'type' => $type]);
    }

    /**
     * Skip creating a row only when both channels are off.
     */
    public function skipsDelivery(User $user, NotificationType $type): bool
    {
        return $this->isMuted($user, $type) && $this->isEmailMuted($user, $type);
    }

    /**
     * @return array<string, bool> type value => enabled
     */
    public function forUser(User $user): array
    {
        return $this->enabledMap($user, UserNotificationMute::class);
    }

    /**
     * @return array<string, bool> type value => e-mail enabled
     */
    public function emailForUser(User $user): array
    {
        return $this->enabledMap($user, UserNotificationEmailMute::class);
    }

    /**
     * @return list<string>
     */
    public function mutedInAppValues(User $user): array
    {
        $muted = [];
        foreach ($this->forUser($user) as $value => $enabled) {
            if (!$enabled) {
                $muted[] = $value;
            }
        }

        return $muted;
    }

    /**
     * @return list<string>
     */
    public function mutedEmailValues(User $user): array
    {
        $muted = [];
        foreach ($this->emailForUser($user) as $value => $enabled) {
            if (!$enabled) {
                $muted[] = $value;
            }
        }

        return $muted;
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
                if (NotificationType::ApplicationDecided !== $type && NotificationType::ChildNewContent !== $type) {
                    $types[] = $type;
                }
            }

            return $types;
        }
        if (\in_array('ROLE_TEACHER', $roles, true)) {
            return [NotificationType::AnnouncementPublished, NotificationType::SupportReplied];
        }
        if (\in_array('ROLE_PARENT', $roles, true)) {
            return [NotificationType::ChildNewContent, NotificationType::SupportReplied];
        }

        return [NotificationType::SupportReplied];
    }

    /**
     * @param list<string> $enabledValues type values the user left checked; unknown values are ignored.
     *                                    Only the types shown to this user are changed.
     */
    public function save(User $user, array $enabledValues): void
    {
        $this->saveChannel($user, $enabledValues, UserNotificationMute::class);
    }

    /**
     * @param list<string> $enabledValues
     */
    public function saveEmail(User $user, array $enabledValues): void
    {
        $this->saveChannel($user, $enabledValues, UserNotificationEmailMute::class);
    }

    /**
     * @param class-string<UserNotificationMute|UserNotificationEmailMute> $muteClass
     *
     * @return array<string, bool>
     */
    private function enabledMap(User $user, string $muteClass): array
    {
        $enabled = [];
        foreach (NotificationType::cases() as $type) {
            $enabled[$type->value] = true;
        }
        foreach ($this->entityManager->getRepository($muteClass)->findBy(['user' => $user]) as $mute) {
            $enabled[$mute->getType()->value] = false;
        }
        $enabled[NotificationType::ApplicationDecided->value] = true;

        return $enabled;
    }

    /**
     * @param list<string>                                                 $enabledValues
     * @param class-string<UserNotificationMute|UserNotificationEmailMute> $muteClass
     */
    private function saveChannel(User $user, array $enabledValues, string $muteClass): void
    {
        $repository = $this->entityManager->getRepository($muteClass);
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        foreach ($this->typesFor($user) as $type) {
            $existing = $repository->findOneBy(['user' => $user, 'type' => $type]);
            $wanted = \in_array($type->value, $enabledValues, true);
            if ($wanted && null !== $existing) {
                $this->entityManager->remove($existing);
            } elseif (!$wanted && null === $existing) {
                $this->entityManager->persist(new $muteClass($user, $type, $now));
            }
        }
        $this->entityManager->flush();
    }
}
