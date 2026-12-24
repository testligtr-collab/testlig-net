<?php

declare(strict_types=1);

namespace App\Enum;

enum AnnouncementAudience: string
{
    case Everyone = 'everyone';
    case Students = 'students';
    case Teachers = 'teachers';

    public function label(): string
    {
        return match ($this) {
            self::Everyone => 'Öğrenciler ve öğretmenler',
            self::Students => 'Yalnız öğrenciler',
            self::Teachers => 'Yalnız öğretmenler',
        };
    }
}
