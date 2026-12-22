<?php

declare(strict_types=1);

namespace App\Enum;

enum SchoolStage: string
{
    case Ilkokul = 'ilkokul';
    case Ortaokul = 'ortaokul';
    case Lise = 'lise';

    public function label(): string
    {
        return match ($this) {
            self::Ilkokul => 'İlkokul',
            self::Ortaokul => 'Ortaokul',
            self::Lise => 'Lise',
        };
    }

    public static function fromInput(string $value): ?self
    {
        $key = strtr(mb_strtolower(trim($value), 'UTF-8'), ['ı' => 'i', 'i̇' => 'i']);

        return self::tryFrom($key);
    }

    /**
     * Splits a cell such as "İlkokul · Ortaokul" or "ilkokul, ortaokul".
     * Returns null when any part is not a known stage.
     *
     * @return list<self>|null
     */
    public static function parseList(string $value): ?array
    {
        $value = trim($value);
        if ('' === $value) {
            return [];
        }

        $parts = preg_split('/\s*(?:[,;·|\/+]|\s+ve\s+)\s*/u', $value) ?: [];
        $stages = [];
        foreach ($parts as $part) {
            if ('' === trim($part)) {
                continue;
            }
            $stage = self::fromInput($part);
            if (!$stage instanceof self) {
                return null;
            }
            $stages[$stage->value] = $stage;
        }

        $ordered = [];
        foreach (self::cases() as $case) {
            if (isset($stages[$case->value])) {
                $ordered[] = $case;
            }
        }

        return $ordered;
    }

    /**
     * @param list<self> $stages
     */
    public static function labels(array $stages): string
    {
        return implode(' · ', array_map(static fn (self $stage): string => $stage->label(), $stages));
    }
}
