<?php

declare(strict_types=1);

namespace App\Enum;

enum SchoolSuggestionStatus: string
{
    case Bekliyor = 'bekliyor';
    case Onaylandi = 'onaylandi';
    case Birlestirildi = 'birlestirildi';
    case Reddedildi = 'reddedildi';

    public function label(): string
    {
        return match ($this) {
            self::Bekliyor => 'Bekliyor',
            self::Onaylandi => 'Onaylandı',
            self::Birlestirildi => 'Birleştirildi',
            self::Reddedildi => 'Reddedildi',
        };
    }
}
