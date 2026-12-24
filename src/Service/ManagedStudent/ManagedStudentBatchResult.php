<?php

declare(strict_types=1);

namespace App\Service\ManagedStudent;

final readonly class ManagedStudentBatchResult
{
    /**
     * @param list<ManagedStudentCredential> $credentials
     * @param list<ManagedStudentRowError>   $errors
     */
    public function __construct(
        public array $credentials,
        public array $errors,
    ) {
    }
}
