<?php

declare(strict_types=1);

namespace App\MicrosoftLogin;

/**
 * The Microsoft identity is verified but no Testlig account exists for it. Carries only the
 * verified claims the sign-up completion step needs; never shown to the user as-is.
 */
final class MicrosoftSignupRequiredException extends \RuntimeException
{
    public function __construct(
        public readonly string $sub,
        public readonly string $email,
        public readonly string $givenName,
        public readonly string $familyName,
    ) {
        parent::__construct('Microsoft sign-up required.');
    }
}
