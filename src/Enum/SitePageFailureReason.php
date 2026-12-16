<?php

declare(strict_types=1);

namespace App\Enum;

enum SitePageFailureReason: string
{
    case InvalidInput = 'invalid_input';
    case InvalidTransition = 'invalid_transition';
    case Unauthorized = 'unauthorized';
    case NotFound = 'not_found';
    case Conflict = 'conflict';
}
