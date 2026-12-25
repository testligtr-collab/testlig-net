<?php

declare(strict_types=1);

namespace App\Enum;

enum AttendanceStatus: string
{
    case Present = 'present';
    case Absent = 'absent';
    case Late = 'late';
    case Excused = 'excused';

    public function label(): string
    {
        return match ($this) {
            self::Present => 'Geldi',
            self::Absent => 'Gelmedi',
            self::Late => 'Geç kaldı',
            self::Excused => 'İzinli',
        };
    }
}
