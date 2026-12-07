<?php

declare(strict_types=1);

namespace App\Service\Support;

use App\Entity\SupportTicket;

/**
 * Plain-text validation and Istanbul timestamp formatting for support tickets.
 * Control characters and whitespace-only content are rejected; Twig escapes HTML output.
 */
final class SupportTicketText
{
    public const SUBJECT_MIN = SupportTicket::SUBJECT_MIN;
    public const SUBJECT_MAX = SupportTicket::SUBJECT_MAX;
    public const BODY_MIN = SupportTicket::BODY_MIN;
    public const BODY_MAX = SupportTicket::BODY_MAX;
    public const REPLY_MIN = SupportTicket::REPLY_MIN;
    public const REPLY_MAX = SupportTicket::REPLY_MAX;

    /**
     * @throws \InvalidArgumentException with a Turkish user-safe message
     */
    public static function subject(string $value): string
    {
        return self::normalize($value, self::SUBJECT_MIN, self::SUBJECT_MAX, 'Konu', multiline: false);
    }

    /**
     * @throws \InvalidArgumentException with a Turkish user-safe message
     */
    public static function body(string $value): string
    {
        return self::normalize($value, self::BODY_MIN, self::BODY_MAX, 'Mesaj');
    }

    /**
     * @throws \InvalidArgumentException with a Turkish user-safe message
     */
    public static function reply(string $value): string
    {
        return self::normalize($value, self::REPLY_MIN, self::REPLY_MAX, 'Yanıt');
    }

    public static function isRequestToken(string $value): bool
    {
        return 1 === preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $value);
    }

    public static function excerpt(string $value, int $max = 90): string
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

    /**
     * @throws \InvalidArgumentException with a Turkish user-safe message
     */
    public static function normalize(string $value, int $min, int $max, string $label, bool $multiline = true): string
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
