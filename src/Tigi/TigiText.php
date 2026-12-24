<?php

declare(strict_types=1);

namespace App\Tigi;

/**
 * Turkish-aware normalization and intent checks shared by matching and later widget/admin preview.
 */
final class TigiText
{
    public const OFF_TOPIC = '/(\d\s*[x×+\-*\/÷=]\s*\d)|(?<!\p{L})çöz(?!\p{L})|(?<!\p{L})cevabı\s+ne(?!\p{L})|(?<!\p{L})hesapla(?!\p{L})|ödevimi\s+(yap|çöz)/iu';

    public const PERSONAL_DATA = '/\b\d{11}\b|\b0?5\d{2}[\s-]?\d{3}[\s-]?\d{2}[\s-]?\d{2}\b|şifrem\s*[:=]|parolam\s*[:=]/iu';

    public static function normalize(string $value): string
    {
        $value = str_replace(['I', 'İ'], ['ı', 'i'], $value);
        $value = mb_strtolower($value, 'UTF-8');
        $value = preg_replace("/[’'`´]/u", '', $value) ?? '';
        $value = preg_replace('/[^\p{L}\p{N}_\s+\-=x×÷*\/.]/u', ' ', $value) ?? '';
        $value = preg_replace('/\s+/u', ' ', $value) ?? '';

        return trim($value);
    }

    public static function isOffTopic(string $question): bool
    {
        return 1 === preg_match(self::OFF_TOPIC, self::normalize($question));
    }

    public static function containsPersonalData(string $question): bool
    {
        return 1 === preg_match(self::PERSONAL_DATA, $question);
    }
}
