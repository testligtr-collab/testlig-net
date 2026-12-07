<?php

declare(strict_types=1);

namespace App\Service\Blog;

use App\Exception\BlogPostException;

final class BlogText
{
    public const CATEGORY_MIN = 2;
    public const CATEGORY_MAX = 80;
    public const TITLE_MIN = 3;
    public const TITLE_MAX = 180;
    public const SUMMARY_MIN = 10;
    public const SUMMARY_MAX = 500;
    public const BODY_MIN = 20;
    public const BODY_MAX = 20000;

    public static function plain(string $value, int $min, int $max, bool $multiline, string $fieldLabel): string
    {
        $value = trim($value);
        if (1 !== preg_match('//u', $value)) {
            throw BlogPostException::invalidInput($fieldLabel.' geçersiz karakter içeriyor.');
        }
        if (str_contains($value, '<') || str_contains($value, '>')) {
            throw BlogPostException::invalidInput($fieldLabel.' HTML etiketi veya < > karakteri içeremez.');
        }
        $pattern = $multiline
            ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/'
            : '/[\x00-\x1F\x7F]/';
        if (1 === preg_match($pattern, $value)) {
            throw BlogPostException::invalidInput($fieldLabel.' geçersiz kontrol karakteri içeriyor.');
        }
        $length = mb_strlen($value, 'UTF-8');
        if (0 === $length) {
            throw BlogPostException::invalidInput($fieldLabel.' boş olamaz.');
        }
        if ($length < $min || $length > $max) {
            throw BlogPostException::invalidInput(\sprintf('%s %d ile %d karakter arasında olmalıdır.', $fieldLabel, $min, $max));
        }

        return $value;
    }

    public static function slug(string $value, string $fallback): string
    {
        $map = [
            'ç' => 'c', 'ğ' => 'g', 'ı' => 'i', 'ö' => 'o', 'ş' => 's', 'ü' => 'u',
            'Ç' => 'c', 'Ğ' => 'g', 'İ' => 'i', 'I' => 'i', 'Ö' => 'o', 'Ş' => 's', 'Ü' => 'u',
        ];
        $slug = mb_strtolower(strtr($value, $map), 'UTF-8');
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
        $slug = trim($slug, '-');
        if ('' === $slug) {
            $slug = $fallback;
        }

        $truncated = mb_substr($slug, 0, 80, 'UTF-8');
        $truncated = trim($truncated, '-');

        return '' !== $truncated ? $truncated : $fallback;
    }

    public static function formatIstanbul(\DateTimeImmutable $instant): string
    {
        return $instant
            ->setTimezone(new \DateTimeZone('Europe/Istanbul'))
            ->format('d.m.Y H:i');
    }
}
