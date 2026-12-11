<?php

declare(strict_types=1);

namespace App\Service\Admin;

/**
 * Safe display helpers for commerce admin read surfaces (no full emails).
 */
final class AdminCommercePii
{
    public static function maskEmail(string $normalized): string
    {
        $at = strpos($normalized, '@');
        if (false === $at || $at < 1) {
            return '***';
        }

        return substr($normalized, 0, 1).'***@'.substr($normalized, $at + 1);
    }

    public static function personLabel(string $firstName, string $lastName, string $normalizedEmail): string
    {
        $name = trim($firstName.' '.$lastName);
        if ('' === $name) {
            return self::maskEmail($normalizedEmail);
        }

        return $name;
    }
}
