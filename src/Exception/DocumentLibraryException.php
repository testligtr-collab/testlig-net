<?php

declare(strict_types=1);

namespace App\Exception;

final class DocumentLibraryException extends \RuntimeException
{
    public static function notFound(): self
    {
        return new self('not_found');
    }

    public static function invalid(string $message): self
    {
        return new self($message);
    }

    public static function forbidden(): self
    {
        return new self('forbidden');
    }
}
