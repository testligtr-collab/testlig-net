<?php

declare(strict_types=1);

namespace App\Service\Notification;

use App\Announcement\AnnouncementManager;
use App\Entity\Announcement;
use App\Enum\InstitutionMembershipRole;
use App\Enum\NotificationType;

final class AnnouncementNotificationFanout
{
    public function __construct(
        private readonly NotificationPublisher $publisher,
        private readonly AnnouncementManager $announcements,
    ) {
    }

    public function afterPublish(Announcement $announcement): int
    {
        $sent = 0;
        $id = $announcement->getId()->toRfc4122();
        foreach ($this->announcements->recipients($announcement) as $recipient) {
            $student = InstitutionMembershipRole::Student === $recipient['role'];
            $notification = $this->publisher->deliver(
                $recipient['user'],
                NotificationType::AnnouncementPublished,
                'Yeni duyuru',
                $announcement->getTitle(),
                'announcement',
                $announcement->getId(),
                $student ? 'app_student_announcements' : 'app_teacher_announcements',
                null,
                'announcement:'.$id.':'.$recipient['user']->getId()->toRfc4122(),
            );
            if (null !== $notification) {
                ++$sent;
            }
        }

        return $sent;
    }
}
