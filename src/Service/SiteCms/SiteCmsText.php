<?php

declare(strict_types=1);

namespace App\Service\SiteCms;

use App\Enum\SiteCmsKind;
use App\Exception\SiteCmsException;

/**
 * Plain-text and safe-link rules for FAQ, footer, and featured cards.
 */
final class SiteCmsText
{
    public const TITLE_MIN = 3;
    public const TITLE_MAX = 180;
    public const BODY_MIN = 3;
    public const BODY_MAX = 2000;
    public const HREF_MAX = 300;
    public const KIND_LIMIT = 40;

    public static function title(string $value): string
    {
        return self::plain($value, self::TITLE_MIN, self::TITLE_MAX, false, 'Başlık');
    }

    public static function body(string $value): string
    {
        return self::plain($value, self::BODY_MIN, self::BODY_MAX, true, 'Metin');
    }

    public static function href(SiteCmsKind $kind, string $value): ?string
    {
        $value = trim($value);
        if (!$kind->needsHref()) {
            if ('' !== $value) {
                throw SiteCmsException::invalid('SSS kaydında bağlantı olmaz.');
            }

            return null;
        }
        if ('' === $value) {
            throw SiteCmsException::invalid('Bağlantı gerekli.');
        }
        if (mb_strlen($value, 'UTF-8') > self::HREF_MAX) {
            throw SiteCmsException::invalid('Bağlantı en fazla 300 karakter olabilir.');
        }
        if (str_contains($value, '<') || str_contains($value, '>') || str_contains($value, '\\') || 1 === preg_match('/\s/', $value)) {
            throw SiteCmsException::invalid('Bağlantı geçersiz.');
        }
        if (str_starts_with($value, '/') && !str_starts_with($value, '//')) {
            return $value;
        }
        if (1 === preg_match('#^https://[A-Za-z0-9.-]+(?::[0-9]{1,5})?(?:/[^\s]*)?$#', $value)) {
            return $value;
        }

        throw SiteCmsException::invalid('Bağlantı site içi yol veya https adresi olmalı.');
    }

    private static function plain(string $value, int $min, int $max, bool $multiline, string $label): string
    {
        $value = trim($value);
        if (1 !== preg_match('//u', $value)) {
            throw SiteCmsException::invalid($label.' geçersiz karakter içeriyor.');
        }
        if (str_contains($value, '<') || str_contains($value, '>')) {
            throw SiteCmsException::invalid($label.' HTML veya < > içeremez.');
        }
        $pattern = $multiline ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/' : '/[\x00-\x1F\x7F]/';
        if (1 === preg_match($pattern, $value)) {
            throw SiteCmsException::invalid($label.' geçersiz kontrol karakteri içeriyor.');
        }
        $length = mb_strlen($value, 'UTF-8');
        if ($length < $min || $length > $max) {
            throw SiteCmsException::invalid(\sprintf('%s %d ile %d karakter arasında olmalı.', $label, $min, $max));
        }

        return $value;
    }
}
