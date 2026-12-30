<?php

declare(strict_types=1);

namespace App\Enum;

enum NotificationType: string
{
    case HomeworkAssigned = 'homework_assigned';
    case HomeworkEvaluated = 'homework_evaluated';
    case QnaAnswered = 'qna_answered';
    case SupportReplied = 'support_replied';
    case AnnouncementPublished = 'announcement_published';
    case TeacherNoteWritten = 'teacher_note_written';
    case BadgeEarned = 'badge_earned';
    case ApplicationDecided = 'application_decided';
    case ChildNewContent = 'child_new_content';

    public function label(): string
    {
        return match ($this) {
            self::HomeworkAssigned => 'Ödev atandı',
            self::HomeworkEvaluated => 'Ödev değerlendirildi',
            self::QnaAnswered => 'Soru yanıtlandı',
            self::SupportReplied => 'Destek yanıtlandı',
            self::AnnouncementPublished => 'Yeni duyuru',
            self::TeacherNoteWritten => 'Öğretmen notu',
            self::BadgeEarned => 'Yeni rozet',
            self::ApplicationDecided => 'Başvuru sonucu',
            self::ChildNewContent => 'Çocuğum için yeni içerik',
        };
    }

    /**
     * Shown on the notification settings page: when the user gets this notification.
     */
    public function settingDescription(): string
    {
        return match ($this) {
            self::HomeworkAssigned => 'Öğretmenin sana yeni bir ödev verdiğinde',
            self::HomeworkEvaluated => 'Teslim ettiğin ödev değerlendirildiğinde',
            self::QnaAnswered => 'Sorduğun soruya yanıt geldiğinde',
            self::SupportReplied => 'Destek talebine yanıt geldiğinde',
            self::AnnouncementPublished => 'Okulun ya da sınıfın yeni bir duyuru yayınladığında',
            self::TeacherNoteWritten => 'Öğretmenin sana not yazdığında',
            self::BadgeEarned => 'Yeni bir rozet kazandığında',
            self::ApplicationDecided => 'Öğretmen ya da kurum başvurun sonuçlandığında',
            self::ChildNewContent => 'Çocuğunun sınıfında yeni test, video ya da doküman yayınlandığında (haftada bir toplu bildirim, pazartesi)',
        };
    }
}
