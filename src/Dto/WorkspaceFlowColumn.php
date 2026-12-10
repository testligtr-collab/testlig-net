<?php

declare(strict_types=1);

namespace App\Dto;

/**
 * One column of the workspace content flow (Taslak / İncelemede / Yayında). The count is the real
 * total in the same scope; items are the newest few rows of it.
 */
final readonly class WorkspaceFlowColumn
{
    /**
     * @param list<WorkspaceDashboardItem> $items
     */
    public function __construct(
        public string $key,
        public string $label,
        public int $count,
        public array $items,
        public string $href,
        public string $scopeHint,
    ) {
    }
}
