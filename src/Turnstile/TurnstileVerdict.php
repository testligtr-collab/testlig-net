<?php

declare(strict_types=1);

namespace App\Turnstile;

enum TurnstileVerdict
{
    case Accepted;
    case Rejected;
    case Unavailable;
}
