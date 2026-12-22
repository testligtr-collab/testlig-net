<?php

declare(strict_types=1);

namespace App\Enum;

enum TeachingKind: string
{
    case Sinif = 'sinif';
    case Brans = 'brans';

    public function label(): string
    {
        return match ($this) {
            self::Sinif => 'Sınıf öğretmeni',
            self::Brans => 'Branş öğretmeni',
        };
    }
}
