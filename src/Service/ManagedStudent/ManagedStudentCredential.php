<?php

declare(strict_types=1);

namespace App\Service\ManagedStudent;

/**
 * Sign-in card data. The plain password lives only in this object for one response;
 * it is never stored, logged or put in the session.
 */
final readonly class ManagedStudentCredential
{
    public function __construct(
        public string $fullName,
        public string $schoolNumber,
        public string $classroomName,
        public string $username,
        #[\SensitiveParameter]
        public string $plainPassword,
    ) {
    }
}
