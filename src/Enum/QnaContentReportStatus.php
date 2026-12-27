<?php

declare(strict_types=1);

namespace App\Enum;

enum QnaContentReportStatus: string
{
    case Open = 'open';
    case Resolved = 'resolved';
    case Dismissed = 'dismissed';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Açık',
            self::Resolved => 'İşlem yapıldı',
            self::Dismissed => 'Yersiz bulundu',
        };
    }
}
