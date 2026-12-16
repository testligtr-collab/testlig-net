<?php

declare(strict_types=1);

namespace App\Dto;

use App\Entity\FeedbackSubmission;

/**
 * One database-paginated slice of feedback entries in created_at DESC, id DESC order.
 */
final readonly class FeedbackPage
{
    /**
     * @param list<FeedbackSubmission> $rows
     */
    public function __construct(
        public array $rows,
        public int $total,
        public int $page,
        public int $lastPage,
        public int $pageSize,
    ) {
    }
}
