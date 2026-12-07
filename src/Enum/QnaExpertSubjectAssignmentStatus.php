<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Lifecycle status of an admin-approved platform Q&A expert–subject scope assignment.
 */
enum QnaExpertSubjectAssignmentStatus: string
{
    case Active = 'active';
    case Revoked = 'revoked';
}
