<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Who created and manages the account (Görev 82).
 *
 * Self-service accounts always carry a real, verifiable email. Institution-managed
 * student accounts are created by an institution or teacher for one student, sign in
 * with a username and have no deliverable email.
 */
enum UserAccountOrigin: string
{
    case SelfService = 'self_service';
    case InstitutionManaged = 'institution_managed';
    /** Role preview ("Rol olarak gez"): Super Admin browses as this account; no password login, no mail. */
    case Demo = 'demo';
}
