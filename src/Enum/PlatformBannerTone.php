<?php

declare(strict_types=1);

namespace App\Enum;

enum PlatformBannerTone: string
{
    case Info = 'info';
    case Success = 'success';
    case Warning = 'warning';

    public function label(): string
    {
        return match ($this) {
            self::Info => 'Bilgi',
            self::Success => 'Olumlu',
            self::Warning => 'Uyarı',
        };
    }
}
