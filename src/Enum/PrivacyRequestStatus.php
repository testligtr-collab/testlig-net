<?php

declare(strict_types=1);

namespace App\Enum;

enum PrivacyRequestStatus: string
{
    case Open = 'open';
    case Completed = 'completed';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'İnceleniyor',
            self::Completed => 'Tamamlandı',
            self::Rejected => 'Reddedildi',
        };
    }
}
