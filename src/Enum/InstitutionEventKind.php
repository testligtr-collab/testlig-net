<?php

declare(strict_types=1);

namespace App\Enum;

enum InstitutionEventKind: string
{
    case Exam = 'exam';
    case Holiday = 'holiday';
    case Meeting = 'meeting';
    case Trip = 'trip';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Exam => 'Sınav',
            self::Holiday => 'Tatil',
            self::Meeting => 'Toplantı',
            self::Trip => 'Gezi',
            self::Other => 'Diğer',
        };
    }
}
