<?php

declare(strict_types=1);

namespace App\Service\Notification;

use App\Entity\User;
use App\Repository\UserNotificationRepository;
use App\Time\UtcInstant;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Uuid;

final class NotificationInbox
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserNotificationRepository $notifications,
        private readonly ClockInterface $clock,
    ) {
    }

    public function markRead(User $actor, Uuid $id): void
    {
        $notification = $this->notifications->findOwned($id, $actor);
        if (null === $notification) {
            throw new NotFoundHttpException('Not Found');
        }
        if ($notification->isRead()) {
            return;
        }

        $notification->markRead(UtcInstant::ensure($this->clock->now()));
        $this->entityManager->flush();
    }

    public function markAllRead(User $actor): int
    {
        return $this->notifications->markAllRead($actor, UtcInstant::ensure($this->clock->now()));
    }
}
