<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Uid\Uuid;

/**
 * Outcome of a feedback create call; created=false means the same form token was already used.
 */
final readonly class FeedbackCreateResult
{
    public function __construct(
        public Uuid $feedbackId,
        public bool $created,
    ) {
    }
}
