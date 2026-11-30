<?php

declare(strict_types=1);

namespace App\Dto;

final readonly class QnaStudentQuestionDetail
{
    public function __construct(
        public string $id,
        public int $gradeValue,
        public string $subjectName,
        public string $unitName,
        public string $topicName,
        public string $topicHref,
        public string $statusKey,
        public string $statusLabel,
        public bool $answered,
        public ?string $questionText,
        public string $createdAtLocal,
        public ?string $answerText,
        public ?string $answeredAtLocal,
        public bool $moderated = false,
        public ?string $moderationNotice = null,
    ) {
    }
}
