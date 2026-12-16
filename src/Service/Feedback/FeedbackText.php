<?php

declare(strict_types=1);

namespace App\Service\Feedback;

use App\Entity\FeedbackSubmission;
use App\Service\Support\SupportTicketText;

/**
 * Plain-text validation for user feedback, sharing the support ticket normalization rules
 * (control characters and whitespace-only content rejected; Twig escapes HTML output).
 */
final class FeedbackText
{
    public const SUBJECT_MIN = FeedbackSubmission::SUBJECT_MIN;
    public const SUBJECT_MAX = FeedbackSubmission::SUBJECT_MAX;
    public const BODY_MIN = FeedbackSubmission::BODY_MIN;
    public const BODY_MAX = FeedbackSubmission::BODY_MAX;

    /**
     * @throws \InvalidArgumentException with a Turkish user-safe message
     */
    public static function subject(string $value): string
    {
        return SupportTicketText::normalize($value, self::SUBJECT_MIN, self::SUBJECT_MAX, 'Konu', multiline: false);
    }

    /**
     * @throws \InvalidArgumentException with a Turkish user-safe message
     */
    public static function body(string $value): string
    {
        return SupportTicketText::normalize($value, self::BODY_MIN, self::BODY_MAX, 'Mesaj');
    }

    public static function isRequestToken(string $value): bool
    {
        return SupportTicketText::isRequestToken($value);
    }
}
