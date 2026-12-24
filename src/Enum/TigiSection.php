<?php

declare(strict_types=1);

namespace App\Enum;

enum TigiSection: string
{
    case Genel = 'genel';
    case Ogrenci = 'ogrenci';
    case Veli = 'veli';
    case Ogretmen = 'ogretmen';
    case Kurum = 'kurum';
    case Admin = 'admin';

    public function label(): string
    {
        return match ($this) {
            self::Genel => 'Genel',
            self::Ogrenci => 'Öğrenci',
            self::Veli => 'Veli',
            self::Ogretmen => 'Öğretmen',
            self::Kurum => 'Kurum',
            self::Admin => 'Yönetim',
        };
    }

    public function isRoleSection(): bool
    {
        return self::Genel !== $this;
    }
}
