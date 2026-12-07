<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Moderation state of a user feedback entry.
 *
 * Spam is an internal moderation outcome: owner-facing views use FeedbackSubmission::getUserFacingStatus(),
 * which maps spam back to the pre-spam status, so userLabel()/userKey() never reveal it.
 */
enum FeedbackStatus: string
{
    case New = 'new';
    case Reviewed = 'reviewed';
    case Spam = 'spam';

    public function adminLabel(): string
    {
        return match ($this) {
            self::New => 'Yeni',
            self::Reviewed => 'İncelendi',
            self::Spam => 'Spam',
        };
    }

    public function adminBadgeVariant(): string
    {
        return match ($this) {
            self::New => 'warning',
            self::Reviewed => 'success',
            self::Spam => 'danger',
        };
    }

    public function userLabel(): string
    {
        return match ($this) {
            self::New => 'Alındı',
            self::Reviewed, self::Spam => 'İncelendi',
        };
    }

    public function userKey(): string
    {
        return match ($this) {
            self::New => 'received',
            self::Reviewed, self::Spam => 'reviewed',
        };
    }
}
