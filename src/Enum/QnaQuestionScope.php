<?php

declare(strict_types=1);

namespace App\Enum;

enum QnaQuestionScope: string
{
    case Platform = 'platform';
    case Institution = 'institution';

    public function label(): string
    {
        return match ($this) {
            self::Platform => 'Platform',
            self::Institution => 'Kurum',
        };
    }
}
