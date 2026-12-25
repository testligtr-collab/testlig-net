<?php

declare(strict_types=1);

namespace App\Exception;

final class StudentSavedQuestionException extends \RuntimeException
{
    public function __construct(private readonly string $reason)
    {
        parent::__construct($reason);
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    public static function notFound(): self
    {
        return new self('not_found');
    }

    public static function limit(): self
    {
        return new self('limit');
    }

    public static function note(): self
    {
        return new self('note');
    }
}
