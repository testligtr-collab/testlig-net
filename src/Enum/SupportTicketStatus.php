<?php

declare(strict_types=1);

namespace App\Enum;

enum SupportTicketStatus: string
{
    case Awaiting = 'awaiting';
    case Answered = 'answered';

    public function label(): string
    {
        return match ($this) {
            self::Awaiting => 'Yanıt bekliyor',
            self::Answered => 'Yanıtlandı',
        };
    }

    public function badgeVariant(): string
    {
        return match ($this) {
            self::Awaiting => 'warning',
            self::Answered => 'success',
        };
    }
}
