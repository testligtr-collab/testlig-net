<?php

declare(strict_types=1);

namespace App\Enum;

enum QnaQuestionStatus: string
{
    case Pending = 'pending';
    case Answered = 'answered';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Yanıt bekliyor',
            self::Answered => 'Yanıtlandı',
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Pending => 'pending',
            self::Answered => 'answered',
        };
    }
}
