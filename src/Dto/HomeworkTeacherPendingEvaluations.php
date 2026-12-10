<?php

declare(strict_types=1);

namespace App\Dto;

final readonly class HomeworkTeacherPendingEvaluations
{
    /**
     * @param list<HomeworkTeacherPendingEvaluation> $rows newest submission first, capped by the caller's limit
     */
    public function __construct(
        public int $total,
        public array $rows,
    ) {
    }
}
