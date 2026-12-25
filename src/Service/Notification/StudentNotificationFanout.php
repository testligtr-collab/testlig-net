<?php

declare(strict_types=1);

namespace App\Service\Notification;

use App\Entity\StudentNote;
use App\Entity\User;
use App\Enum\NotificationType;
use Symfony\Component\Uid\Uuid;

/**
 * Student-facing notifications for teacher notes and newly earned badges. Bodies never carry
 * the note text: the student reads it on the notes page.
 */
final class StudentNotificationFanout
{
    public function __construct(private readonly NotificationPublisher $publisher)
    {
    }

    public function afterNote(StudentNote $note): void
    {
        $this->publisher->deliver(
            $note->getStudent(),
            NotificationType::TeacherNoteWritten,
            'Öğretmenin sana not yazdı',
            $note->getClassroom()->getName().' sınıfından yeni bir not var.',
            'student_note',
            $note->getId(),
            'app_student_notes',
            null,
            'student_note:'.$note->getId()->toRfc4122(),
        );
    }

    public function afterBadge(User $student, string $badgeKey, string $badgeTitle): void
    {
        $this->publisher->deliver(
            $student,
            NotificationType::BadgeEarned,
            'Yeni rozet kazandın',
            '"'.$badgeTitle.'" rozetini kazandın.',
            'student_badge',
            Uuid::v5(Uuid::fromString('6ba7b811-9dad-11d1-80b4-00c04fd430c8'), $student->getId()->toRfc4122().':'.$badgeKey),
            'app_student_achievements',
            null,
            'badge:'.$student->getId()->toRfc4122().':'.$badgeKey,
        );
    }
}
