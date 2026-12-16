<?php

declare(strict_types=1);

namespace App\Dto;

/**
 * Admin-only candidate question summary for selecting an eligible Q&A source.
 * Never exposes student/expert identities.
 */
final readonly class AdminQnaPublicationSourceOption
{
    public function __construct(
        public string $questionId,
        public int $gradeValue,
        public string $subjectName,
        public string $contextLabel,
        public string $answeredAtLocal,
        public string $questionExcerpt,
    ) {
    }
}
