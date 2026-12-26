<?php

declare(strict_types=1);

namespace App\Enum;

enum SiteCmsStatus: string
{
    case Draft = 'draft';
    case Published = 'published';

    public function labelTr(): string
    {
        return match ($this) {
            self::Draft => 'Taslak',
            self::Published => 'Yayında',
        };
    }
}
