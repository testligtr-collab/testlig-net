<?php

declare(strict_types=1);

namespace App\Dto;

/**
 * Admin moderation list row: visibility, answer status, curriculum context, safe text excerpt, timestamps.
 * Never exposes student identity, email, profile, or expert identity.
 */
final readonly class AdminQnaModerationRow
{
    public function __construct(
        public string $id,
        public string $visibilityKey,
        public string $visibilityVariant,
        public string $visibilityLabel,
        public string $answerStatusVariant,
        public string $answerStatusLabel,
        public string $subjectName,
        public string $contextLabel,
        public string $questionExcerpt,
        public string $createdAtLocal,
        public ?string $moderatedAtLocal,
    ) {
    }
}
