<?php

declare(strict_types=1);

namespace App\Dto;

use App\Entity\QnaQuestion;

final readonly class QnaModerationResult
{
    public function __construct(
        public bool $changed,
        public QnaQuestion $question,
    ) {
    }
}
