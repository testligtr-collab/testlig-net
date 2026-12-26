<?php

declare(strict_types=1);

namespace App\Exception;

final class VideoLibraryException extends \RuntimeException
{
    public static function invalid(string $message): self
    {
        return new self($message);
    }

    public static function notFound(): self
    {
        return new self('Kayıt bulunamadı.');
    }
}
