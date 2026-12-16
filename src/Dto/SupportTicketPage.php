<?php

declare(strict_types=1);

namespace App\Dto;

use App\Entity\SupportTicket;

/**
 * One database-paginated slice of support tickets in created_at DESC, id DESC order.
 */
final readonly class SupportTicketPage
{
    /**
     * @param list<SupportTicket> $rows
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
