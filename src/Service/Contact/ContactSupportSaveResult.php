<?php

declare(strict_types=1);

namespace App\Service\Contact;

use App\Contact\ResolvedContactSupport;

final class ContactSupportSaveResult
{
    public function __construct(
        public readonly bool $changed,
        public readonly int $version,
        public readonly ResolvedContactSupport $resolved,
    ) {
    }
}
