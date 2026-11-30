<?php

declare(strict_types=1);

namespace App\Dto;

/**
 * SuperAdmin-only moderation detail DTO: decision context, question text, optional answer text,
 * and last admin moderation reason. Never includes student/expert email, name, or profile fields.
 */
final readonly class AdminQnaModerationDetail
{
    public function __construct(
        public string $id,
        public int $gradeValue,
        public string $subjectName,
        public string $canonicalSubjectName,
        public string $unitName,
        public string $topicName,
        public string $scopeLabel,
        public string $visibilityKey,
        public string $visibilityVariant,
        public string $visibilityLabel,
        public bool $hidden,
        public string $answerStatusVariant,
        public string $answerStatusLabel,
        public bool $hasAnswer,
        public int $moderationVersion,
        public string $questionText,
        public string $createdAtLocal,
        public ?string $answerText,
        public ?string $answeredAtLocal,
        public ?string $moderationReason,
        public ?string $moderatedAtLocal,
    ) {
    }
}
