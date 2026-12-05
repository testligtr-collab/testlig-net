<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Uid\Uuid;

/**
 * Outcome of a support ticket create call; created=false means the same form token was already used.
 */
final readonly class SupportTicketCreateResult
{
    public function __construct(
        public Uuid $ticketId,
        public bool $created,
    ) {
    }
}
