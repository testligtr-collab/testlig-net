<?php

declare(strict_types=1);

namespace App\School;

/**
 * Case-insensitive key for Turkish place and school names.
 */
final class SchoolNameKey
{
    public static function of(string $name): string
    {
        $name = str_replace(['İ', 'I'], ['i', 'ı'], trim($name));
        $name = mb_strtolower($name, 'UTF-8');
        $name = preg_replace('/\s+/u', ' ', $name) ?? $name;

        return $name;
    }
}
