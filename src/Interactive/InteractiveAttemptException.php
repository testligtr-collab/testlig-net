<?php

declare(strict_types=1);

namespace App\Interactive;

final class InteractiveAttemptException extends \RuntimeException
{
    public function __construct(
        string $message,
        private readonly int $status,
    ) {
        parent::__construct($message);
    }

    public function getStatus(): int
    {
        return $this->status;
    }
}
