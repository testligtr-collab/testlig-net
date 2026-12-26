<?php

declare(strict_types=1);

namespace App\Service\SitePage;

use App\Exception\SitePageException;

/**
 * Plain-text and slug validation for managed site pages.
 *
 * Mirrors the Blog text rules: UTF-8 only, no angle brackets (no free HTML),
 * no control characters, bounded lengths.
 */
final class SitePageText
{
    public const TITLE_MIN = 3;
    public const TITLE_MAX = 180;
    public const SUMMARY_MIN = 10;
    public const SUMMARY_MAX = 500;
    public const BODY_MIN = 20;
    public const BODY_MAX = 20000;
    public const SLUG_MIN = 3;
    public const SLUG_MAX = 80;
    // Per-page SEO overrides share the homepage SEO length contract (PR #255).
    public const SEO_TITLE_MAX = 70;
    public const SEO_DESCRIPTION_MAX = 300;
    public const SLUG_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    /**
     * Slugs a managed page may never take, so it cannot shadow the code-fixed
     * legal routes or other top-level public areas.
     *
     * @var list<string>
     */
    public const RESERVED_SLUGS = [
        'gizlilik',
        'kullanim-kosullari',
        'cerez-politikasi',
        'cocuk-ve-veli-bilgilendirmesi',
        'icerik-lisans-kosullari',
        'sayfalar',
        'dersler',
        'haberler',
        'blog',
        'soru-cevap',
        'giris',
        'kayit',
        'cikis',
        'hesabim',
        'calisma-alani',
        'yonetim',
        'ogrenci',
        'ogretmen',
        'sitemap',
        'robots',
        'iletisim',
        'sss',
    ];

    public static function plain(string $value, int $min, int $max, bool $multiline, string $fieldLabel): string
    {
        $value = trim($value);
        if (1 !== preg_match('//u', $value)) {
            throw SitePageException::invalidInput($fieldLabel.' geçersiz karakter içeriyor.');
        }
        if (str_contains($value, '<') || str_contains($value, '>')) {
            throw SitePageException::invalidInput($fieldLabel.' HTML etiketi veya < > karakteri içeremez.');
        }
        $pattern = $multiline
            ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/'
            : '/[\x00-\x1F\x7F]/';
        if (1 === preg_match($pattern, $value)) {
            throw SitePageException::invalidInput($fieldLabel.' geçersiz kontrol karakteri içeriyor.');
        }
        $length = mb_strlen($value, 'UTF-8');
        if (0 === $length) {
            throw SitePageException::invalidInput($fieldLabel.' boş olamaz.');
        }
        if ($length < $min || $length > $max) {
            throw SitePageException::invalidInput(\sprintf('%s %d ile %d karakter arasında olmalıdır.', $fieldLabel, $min, $max));
        }

        return $value;
    }

    /**
     * Validates an optional plain-text SEO field. Whitespace is normalised and a
     * whitespace-only value is stored as "empty" (null) so the caller's fallback
     * applies; over-length text is rejected, never silently truncated.
     */
    public static function seoPlain(?string $value, int $max, string $fieldLabel): ?string
    {
        if (null === $value) {
            return null;
        }
        $value = trim($value);
        if ('' === $value) {
            return null;
        }
        if (1 !== preg_match('//u', $value)) {
            throw SitePageException::invalidInput($fieldLabel.' geçersiz karakter içeriyor.');
        }
        if (str_contains($value, '<') || str_contains($value, '>')) {
            throw SitePageException::invalidInput($fieldLabel.' HTML etiketi veya < > karakteri içeremez.');
        }
        if (1 === preg_match('/[\x00-\x1F\x7F]/', $value)) {
            throw SitePageException::invalidInput($fieldLabel.' geçersiz kontrol karakteri içeriyor.');
        }
        if (mb_strlen($value, 'UTF-8') > $max) {
            throw SitePageException::invalidInput(\sprintf('%s en fazla %d karakter olabilir.', $fieldLabel, $max));
        }

        return $value;
    }

    /**
     * Validates an explicitly supplied slug. Only the canonical lowercase
     * kebab-case form is accepted; nothing is silently rewritten.
     */
    public static function explicitSlug(string $raw): string
    {
        $slug = trim($raw);
        if ('' === $slug) {
            throw SitePageException::invalidInput('Sayfa adresi boş olamaz.');
        }
        $length = mb_strlen($slug, 'UTF-8');
        if ($length < self::SLUG_MIN || $length > self::SLUG_MAX || 1 !== preg_match(self::SLUG_PATTERN, $slug)) {
            throw SitePageException::invalidInput(\sprintf(
                'Sayfa adresi %d-%d karakter olmalı; yalnızca küçük harf, rakam ve tire içerebilir (ör. hakkimizda, sss).',
                self::SLUG_MIN,
                self::SLUG_MAX,
            ));
        }
        if (\in_array($slug, self::RESERVED_SLUGS, true)) {
            throw SitePageException::invalidInput('Bu adres ayrılmış bir adrestir; farklı bir adres seçin.');
        }

        return $slug;
    }

    public static function isReserved(string $slug): bool
    {
        return \in_array($slug, self::RESERVED_SLUGS, true);
    }

    /**
     * Derives a slug from the title when the admin leaves the slug field empty
     * (same transliteration as Blog). Reserved results fall back safely.
     */
    public static function slugFromTitle(string $title): string
    {
        $map = [
            'ç' => 'c', 'ğ' => 'g', 'ı' => 'i', 'ö' => 'o', 'ş' => 's', 'ü' => 'u',
            'Ç' => 'c', 'Ğ' => 'g', 'İ' => 'i', 'I' => 'i', 'Ö' => 'o', 'Ş' => 's', 'Ü' => 'u',
        ];
        $slug = mb_strtolower(strtr($title, $map), 'UTF-8');
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
        $slug = trim($slug, '-');
        if ('' === $slug) {
            $slug = 'sayfa';
        }

        $truncated = trim(mb_substr($slug, 0, self::SLUG_MAX, 'UTF-8'), '-');
        $slug = '' !== $truncated ? $truncated : 'sayfa';
        if (mb_strlen($slug, 'UTF-8') < self::SLUG_MIN) {
            $slug .= '-sayfa';
        }
        if (self::isReserved($slug)) {
            $slug .= '-sayfa';
        }

        return $slug;
    }

    public static function formatIstanbul(\DateTimeImmutable $instant): string
    {
        return $instant
            ->setTimezone(new \DateTimeZone('Europe/Istanbul'))
            ->format('d.m.Y H:i');
    }
}
