<?php

declare(strict_types=1);

namespace App\Dto;

final readonly class QnaStudentQuestionSummary
{
    public function __construct(
        public string $id,
        public string $subjectName,
        public string $unitName,
        public string $topicName,
        public string $contextLabel,
        public string $statusKey,
        public string $statusLabel,
        public string $excerpt,
        public string $createdAtLocal,
        public string $actionLabel,
        public bool $moderated = false,
    ) {
    }
}
