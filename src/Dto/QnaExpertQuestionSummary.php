<?php

declare(strict_types=1);

namespace App\Dto;

final readonly class QnaExpertQuestionSummary
{
    public function __construct(
        public string $id,
        public int $gradeValue,
        public string $subjectName,
        public string $unitName,
        public string $topicName,
        public string $contextLabel,
        public string $scopeLabel,
        public string $statusKey,
        public string $statusLabel,
        public string $excerpt,
        public string $createdAtLocal,
    ) {
    }
}
