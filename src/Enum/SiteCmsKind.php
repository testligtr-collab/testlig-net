<?php

declare(strict_types=1);

namespace App\Enum;

enum SiteCmsKind: string
{
    case Faq = 'faq';
    case Footer = 'footer';
    case Featured = 'featured';

    public function labelTr(): string
    {
        return match ($this) {
            self::Faq => 'SSS',
            self::Footer => 'Footer bağlantısı',
            self::Featured => 'Öne çıkan kart',
        };
    }

    public function needsHref(): bool
    {
        return self::Faq !== $this;
    }
}
