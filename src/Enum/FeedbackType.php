<?php

declare(strict_types=1);

namespace App\Enum;

enum FeedbackType: string
{
    case Suggestion = 'suggestion';
    case Issue = 'issue';

    public function label(): string
    {
        return match ($this) {
            self::Suggestion => 'Öneri',
            self::Issue => 'Sorun bildirimi',
        };
    }
}
