<?php

declare(strict_types=1);

namespace App\Dto;

/**
 * Admin-only source context displayed alongside the editorial showcase form for verification/anonymization.
 * Never auto-copied into visitor fields and never includes student/expert identifiers.
 */
final readonly class AdminQnaPublicationSourceContext
{
    public function __construct(
        public string $questionId,
        public string $visibilityKey,
        public string $visibilityVariant,
        public string $visibilityLabel,
        public string $answerStatusKey,
        public string $answerStatusVariant,
        public string $answerStatusLabel,
        public string $scopeLabel,
        public int $gradeValue,
        public string $canonicalSubjectName,
        public string $subjectName,
        public string $unitName,
        public string $topicName,
        public string $questionText,
        public ?string $answerText,
        public string $createdAtLocal,
        public ?string $answeredAtLocal,
        public bool $eligibleForPublish,
    ) {
    }
}
