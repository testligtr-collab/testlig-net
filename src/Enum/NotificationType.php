<?php

declare(strict_types=1);

namespace App\Enum;

enum NotificationType: string
{
    case HomeworkAssigned = 'homework_assigned';
    case HomeworkEvaluated = 'homework_evaluated';
    case QnaAnswered = 'qna_answered';
    case SupportReplied = 'support_replied';

    public function label(): string
    {
        return match ($this) {
            self::HomeworkAssigned => 'Ödev atandı',
            self::HomeworkEvaluated => 'Ödev değerlendirildi',
            self::QnaAnswered => 'Soru yanıtlandı',
            self::SupportReplied => 'Destek yanıtlandı',
        };
    }
}
