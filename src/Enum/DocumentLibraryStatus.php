<?php

declare(strict_types=1);

namespace App\Enum;

enum DocumentLibraryStatus: string
{
    case InReview = 'in_review';
    case Published = 'published';
}
