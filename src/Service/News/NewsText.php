<?php

declare(strict_types=1);

namespace App\Service\News;

use App\Exception\NewsArticleException;
use App\Time\UtcInstant;

final class NewsText
{
    public static function plain(string $value, int $min, int $max, bool $multiline): string
    {
        $value = trim($value);
        $length = mb_strlen($value);
        if ($length < $min || $length > $max) {
            throw NewsArticleException::invalidInput();
        }
        if (1 !== preg_match('//u', $value)) {
            throw NewsArticleException::invalidInput();
        }
        if (str_contains($value, '<') || str_contains($value, '>')) {
            throw NewsArticleException::invalidInput();
        }
        $pattern = $multiline
            ? '/[\\x00-\\x08\\x0B\\x0C\\x0E-\\x1F\\x7F]/'
            : '/[\\x00-\\x1F\\x7F]/';
        if (1 === preg_match($pattern, $value)) {
            throw NewsArticleException::invalidInput();
        }

        return $value;
    }

    public static function slug(string $value, string $fallback): string
    {
        $map = [
            'ç' => 'c', 'ğ' => 'g', 'ı' => 'i', 'ö' => 'o', 'ş' => 's', 'ü' => 'u',
            'Ç' => 'c', 'Ğ' => 'g', 'İ' => 'i', 'I' => 'i', 'Ö' => 'o', 'Ş' => 's', 'Ü' => 'u',
        ];
        $slug = mb_strtolower(strtr($value, $map));
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
        $slug = trim($slug, '-');
        if ('' === $slug) {
            $slug = $fallback;
        }

        return mb_substr($slug, 0, 80);
    }

    /**
     * Empty input means publish immediately. A filled value is Europe/Istanbul wall-clock.
     */
    public static function optionalFuturePublishAt(string $raw, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        $raw = trim($raw);
        if ('' === $raw) {
            return null;
        }
        if (1 !== preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $raw)) {
            throw NewsArticleException::invalidSchedule();
        }
        $local = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $raw, new \DateTimeZone('Europe/Istanbul'));
        if (!$local instanceof \DateTimeImmutable || $local->format('Y-m-d\TH:i') !== $raw) {
            throw NewsArticleException::invalidSchedule();
        }
        $utc = UtcInstant::ensure($local);
        if ($utc <= UtcInstant::ensure($now)) {
            throw NewsArticleException::invalidSchedule();
        }

        return $utc;
    }
}
