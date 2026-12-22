<?php

declare(strict_types=1);

namespace App\Enum;

enum SchoolType: string
{
    case Devlet = 'devlet';
    case Ozel = 'ozel';

    public function label(): string
    {
        return match ($this) {
            self::Devlet => 'Devlet',
            self::Ozel => 'Özel',
        };
    }

    public static function fromInput(?string $value): ?self
    {
        if (null === $value) {
            return null;
        }
        $key = self::normalize($value);

        return match ($key) {
            'devlet', 'resmi', 'resmî' => self::Devlet,
            'ozel' => self::Ozel,
            default => null,
        };
    }

    private static function normalize(string $value): string
    {
        $value = mb_strtolower(trim($value), 'UTF-8');

        return strtr($value, ['ö' => 'o', 'î' => 'i']);
    }
}
