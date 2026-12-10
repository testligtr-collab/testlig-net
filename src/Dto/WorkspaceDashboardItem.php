<?php

declare(strict_types=1);

namespace App\Dto;

/**
 * A short owned or reviewable row. The href is the only identifier on the page.
 * $waitingLong marks an in-review row whose last change is older than 48 hours.
 */
final readonly class WorkspaceDashboardItem
{
    public function __construct(
        public string $title,
        public string $kind,
        public string $status,
        public string $updatedAt,
        public string $href,
        public bool $waitingLong = false,
    ) {
    }
}
