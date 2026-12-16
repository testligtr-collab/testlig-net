<?php

declare(strict_types=1);

namespace App\Dto;

/**
 * Visitor-facing editorial showcase card. Strictly excludes source UUIDs, student/expert IDs,
 * private original texts, institution data, and moderation metadata.
 */
final readonly class PublicQnaShowcaseCard
{
    public function __construct(
        public string $slug,
        public string $publicTitle,
        public string $questionExcerpt,
        public string $subjectName,
        public string $subjectSlug,
        public string $topicName,
        public int $gradeValue,
        public string $publishedAtLocal,
    ) {
    }
}
