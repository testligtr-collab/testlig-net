<?php

declare(strict_types=1);

namespace App\Enum;

enum QuestionReportStatus: string
{
    case Open = 'open';
    case Resolved = 'resolved';
    case Dismissed = 'dismissed';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Açık',
            self::Resolved => 'Düzeltildi',
            self::Dismissed => 'Yersiz bulundu',
        };
    }
}
