<?php

declare(strict_types=1);

namespace App\Dto;

use App\Entity\QnaExpertSubjectAssignment;

final readonly class QnaExpertAssignmentResult
{
    public function __construct(
        public bool $created,
        public QnaExpertSubjectAssignment $assignment,
    ) {
    }
}
