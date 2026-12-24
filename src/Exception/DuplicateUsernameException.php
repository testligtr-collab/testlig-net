<?php

declare(strict_types=1);

namespace App\Exception;

final class DuplicateUsernameException extends \RuntimeException
{
    public function __construct(public readonly string $normalizedUsername)
    {
        parent::__construct('This username is already taken.');
    }
}
