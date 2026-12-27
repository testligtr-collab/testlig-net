<?php

declare(strict_types=1);

namespace App\Enum;

enum QnaContentReportTarget: string
{
    case Question = 'question';
    case Answer = 'answer';

    public function label(): string
    {
        return match ($this) {
            self::Question => 'Soru',
            self::Answer => 'Yanıt',
        };
    }
}
