<?php

declare(strict_types=1);

namespace App\Service\ManagedStudent;

final readonly class ManagedStudentRowError
{
    public function __construct(
        public int $row,
        public string $name,
        public string $schoolNumber,
        public string $message,
    ) {
    }
}
