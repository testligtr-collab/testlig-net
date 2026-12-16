<?php

declare(strict_types=1);

namespace App\Dto;

/**
 * Server-side workspace home view switch (?gorunum=). Only authorized tabs are ever built.
 */
final readonly class WorkspaceTab
{
    public function __construct(
        public string $key,
        public string $label,
        public string $href,
        public bool $active,
    ) {
    }
}
