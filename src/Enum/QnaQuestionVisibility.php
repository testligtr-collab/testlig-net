<?php

declare(strict_types=1);

namespace App\Enum;

enum QnaQuestionVisibility: string
{
    case Visible = 'visible';
    case Hidden = 'hidden';

    public function label(): string
    {
        return match ($this) {
            self::Visible => 'Görünür',
            self::Hidden => 'Gizli',
        };
    }

    public function badgeVariant(): string
    {
        return match ($this) {
            self::Visible => 'success',
            self::Hidden => 'danger',
        };
    }

    public function filterParam(): string
    {
        return match ($this) {
            self::Visible => 'gorunur',
            self::Hidden => 'gizli',
        };
    }
}
