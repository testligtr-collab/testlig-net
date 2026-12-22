<?php

declare(strict_types=1);

namespace App\Enum;

enum ExamTarget: string
{
    case Lgs = 'lgs';
    case Tyt = 'tyt';
    case Ayt = 'ayt';

    public function label(): string
    {
        return strtoupper($this->value);
    }
}
