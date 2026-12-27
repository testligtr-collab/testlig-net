<?php

declare(strict_types=1);

namespace App\Seo;

/**
 * Optional plain-text SEO overrides. Whitespace-only values become empty so the
 * caller can fall back; over-length text is rejected, never silently truncated.
 */
final class ContentSeoText
{
    public const TITLE_MAX = 70;
    public const DESCRIPTION_MAX = 300;
    public const OG_TITLE_MAX = 95;
    public const OG_DESCRIPTION_MAX = 300;

    public static function optional(?string $value, int $max, string $fieldLabel): ?string
    {
        if (null === $value) {
            return null;
        }
        $value = trim($value);
        if ('' === $value) {
            return null;
        }
        if (1 !== preg_match('//u', $value)) {
            throw new \InvalidArgumentException($fieldLabel.' geçersiz karakter içeriyor.');
        }
        if (str_contains($value, '<') || str_contains($value, '>')) {
            throw new \InvalidArgumentException($fieldLabel.' HTML etiketi veya < > karakteri içeremez.');
        }
        if (1 === preg_match('/[\x00-\x1F\x7F]/', $value)) {
            throw new \InvalidArgumentException($fieldLabel.' geçersiz kontrol karakteri içeriyor.');
        }
        if (mb_strlen($value, 'UTF-8') > $max) {
            throw new \InvalidArgumentException(\sprintf('%s en fazla %d karakter olabilir.', $fieldLabel, $max));
        }

        return $value;
    }
}
