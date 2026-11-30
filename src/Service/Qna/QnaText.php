<?php

declare(strict_types=1);

namespace App\Service\Qna;

use App\Entity\QnaAnswer;
use App\Entity\QnaPublicPublication;
use App\Entity\QnaQuestion;

/**
 * Plain-text validation and Istanbul timestamp formatting for Q&A V1.
 * Control characters and whitespace-only content are rejected; Twig escapes HTML output.
 */
final class QnaText
{
    public const QUESTION_MIN = QnaQuestion::QUESTION_MIN;
    public const QUESTION_MAX = QnaQuestion::QUESTION_MAX;
    public const ANSWER_MIN = QnaAnswer::ANSWER_MIN;
    public const ANSWER_MAX = QnaAnswer::ANSWER_MAX;
    public const MODERATION_REASON_MIN = QnaQuestion::MODERATION_REASON_MIN;
    public const MODERATION_REASON_MAX = QnaQuestion::MODERATION_REASON_MAX;
    public const PUBLIC_TITLE_MIN = QnaPublicPublication::PUBLIC_TITLE_MIN;
    public const PUBLIC_TITLE_MAX = QnaPublicPublication::PUBLIC_TITLE_MAX;
    public const PUBLIC_QUESTION_MIN = QnaPublicPublication::PUBLIC_QUESTION_MIN;
    public const PUBLIC_QUESTION_MAX = QnaPublicPublication::PUBLIC_QUESTION_MAX;
    public const PUBLIC_ANSWER_MIN = QnaPublicPublication::PUBLIC_ANSWER_MIN;
    public const PUBLIC_ANSWER_MAX = QnaPublicPublication::PUBLIC_ANSWER_MAX;

    /**
     * @throws \InvalidArgumentException with a Turkish user-safe message
     */
    public static function question(string $value): string
    {
        return self::normalize($value, self::QUESTION_MIN, self::QUESTION_MAX, 'Soru metni');
    }

    /**
     * @throws \InvalidArgumentException with a Turkish user-safe message
     */
    public static function answer(string $value): string
    {
        return self::normalize($value, self::ANSWER_MIN, self::ANSWER_MAX, 'Uzman yanıtı');
    }

    /**
     * @throws \InvalidArgumentException with a Turkish user-safe message
     */
    public static function moderationReason(string $value): string
    {
        return self::normalize($value, self::MODERATION_REASON_MIN, self::MODERATION_REASON_MAX, 'Moderasyon gerekçesi');
    }

    /**
     * @throws \InvalidArgumentException with a Turkish user-safe message
     */
    public static function publicTitle(string $value): string
    {
        return self::normalize($value, self::PUBLIC_TITLE_MIN, self::PUBLIC_TITLE_MAX, 'Vitrin başlığı', multiline: false);
    }

    /**
     * @throws \InvalidArgumentException with a Turkish user-safe message
     */
    public static function publicQuestion(string $value): string
    {
        return self::normalize($value, self::PUBLIC_QUESTION_MIN, self::PUBLIC_QUESTION_MAX, 'Yayımlanacak soru metni');
    }

    /**
     * @throws \InvalidArgumentException with a Turkish user-safe message
     */
    public static function publicAnswer(string $value): string
    {
        return self::normalize($value, self::PUBLIC_ANSWER_MIN, self::PUBLIC_ANSWER_MAX, 'Yayımlanacak yanıt metni');
    }

    public static function slug(string $value, string $fallback = 'soru'): string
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

        return mb_substr($slug, 0, 80, 'UTF-8');
    }

    public static function excerpt(string $value, int $max = 120): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($value));
        $clean = \is_string($collapsed) ? $collapsed : trim($value);
        if (mb_strlen($clean, 'UTF-8') <= $max) {
            return $clean;
        }

        return mb_substr($clean, 0, max(1, $max - 1), 'UTF-8').'…';
    }

    public static function formatIstanbul(\DateTimeImmutable $utc): string
    {
        return $utc->setTimezone(new \DateTimeZone('Europe/Istanbul'))->format('d.m.Y H:i');
    }

    public static function formatIstanbulDate(\DateTimeImmutable $utc): string
    {
        return $utc->setTimezone(new \DateTimeZone('Europe/Istanbul'))->format('d.m.Y');
    }

    private static function normalize(string $value, int $min, int $max, string $label, bool $multiline = true): string
    {
        if (1 !== preg_match('//u', $value)) {
            throw new \InvalidArgumentException($label.' geçersiz karakter içeriyor.');
        }

        $value = str_replace(["\r\n", "\r"], "\n", $value);
        if (!$multiline) {
            $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
        }
        $value = trim($value);
        if ('' === $value) {
            throw new \InvalidArgumentException($label.' boş olamaz.');
        }

        $length = mb_strlen($value, 'UTF-8');
        if ($length < $min) {
            throw new \InvalidArgumentException(\sprintf('%s en az %d karakter olmalıdır.', $label, $min));
        }
        if ($length > $max) {
            throw new \InvalidArgumentException(\sprintf('%s en fazla %s karakter olabilir.', $label, number_format($max, 0, ',', '.')));
        }

        $pattern = $multiline
            ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/'
            : '/[\x00-\x1F\x7F]/';
        if (1 === preg_match($pattern, $value)) {
            throw new \InvalidArgumentException($label.' geçersiz karakter içeriyor.');
        }

        return $value;
    }
}
