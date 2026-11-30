<?php

declare(strict_types=1);

namespace App\Service\Qna;

use App\Entity\QnaAnswer;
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

    private static function normalize(string $value, int $min, int $max, string $label): string
    {
        if (1 !== preg_match('//u', $value)) {
            throw new \InvalidArgumentException($label.' geçersiz karakter içeriyor.');
        }

        $value = str_replace(["\r\n", "\r"], "\n", $value);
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

        if (1 === preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)) {
            throw new \InvalidArgumentException($label.' geçersiz karakter içeriyor.');
        }

        return $value;
    }
}
