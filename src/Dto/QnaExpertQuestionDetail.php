<?php

declare(strict_types=1);

namespace App\Dto;

final readonly class QnaExpertQuestionDetail
{
    public function __construct(
        public string $id,
        public int $gradeValue,
        public string $subjectName,
        public string $unitName,
        public string $topicName,
        public string $scopeLabel,
        public string $statusKey,
        public string $statusLabel,
        public bool $pending,
        public string $questionText,
        public string $createdAtLocal,
        public ?string $answerText,
        public ?string $answeredAtLocal,
    ) {
    }
}
