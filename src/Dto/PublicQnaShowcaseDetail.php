<?php

declare(strict_types=1);

namespace App\Dto;

/**
 * Visitor-facing editorial showcase detail. Strictly excludes source UUIDs, student/expert IDs,
 * private original texts, institution data, and moderation metadata.
 */
final readonly class PublicQnaShowcaseDetail
{
    public function __construct(
        public string $slug,
        public string $publicTitle,
        public string $publicQuestionText,
        public string $publicAnswerText,
        public string $subjectName,
        public string $subjectSlug,
        public string $catalogSubjectName,
        public string $unitName,
        public string $topicName,
        public int $gradeValue,
        public string $publishedAtLocal,
    ) {
    }
}
