<?php

declare(strict_types=1);

namespace App\Enum;

enum BlogFailureReason: string
{
    case InvalidInput = 'invalid_input';
    case CategoryRequired = 'category_required';
    case InvalidTransition = 'invalid_transition';
    case SeparationOfDuties = 'separation_of_duties';
    case Unauthorized = 'unauthorized';
    case NotFound = 'not_found';
    case Conflict = 'conflict';
}
