<?php

declare(strict_types=1);

namespace App\Question\Report;

final class QuestionReportException extends \RuntimeException
{
    public static function because(string $message): self
    {
        return new self($message);
    }
}
