<?php

declare(strict_types=1);

namespace App\Calendar;

final class InstitutionCalendarException extends \RuntimeException
{
    public static function because(string $message): self
    {
        return new self($message);
    }
}
