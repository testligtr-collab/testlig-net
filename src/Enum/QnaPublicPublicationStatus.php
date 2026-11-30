<?php

declare(strict_types=1);

namespace App\Enum;

enum QnaPublicPublicationStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Unpublished = 'unpublished';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Taslak',
            self::Published => 'Yayında',
            self::Unpublished => 'Yayından kaldırıldı',
        };
    }

    public function badgeVariant(): string
    {
        return match ($this) {
            self::Draft => 'neutral',
            self::Published => 'success',
            self::Unpublished => 'warning',
        };
    }

    public function filterParam(): string
    {
        return match ($this) {
            self::Draft => 'taslak',
            self::Published => 'yayinda',
            self::Unpublished => 'yayindan-kaldirildi',
        };
    }

    public function canPublish(): bool
    {
        return self::Draft === $this || self::Unpublished === $this;
    }

    public function canUnpublish(): bool
    {
        return self::Published === $this;
    }
}
