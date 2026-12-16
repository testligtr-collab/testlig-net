<?php

declare(strict_types=1);

namespace App\Dto;

/**
 * Privacy-safe admin summary row: status, scope, curriculum context, timestamps only.
 * Never includes student identity, question text, or answer text.
 */
final readonly class AdminQnaOverviewRow
{
    public function __construct(
        public string $statusKey,
        public string $statusLabel,
        public string $scopeLabel,
        public string $contextLabel,
        public string $createdAtLocal,
        public ?string $answeredAtLocal,
    ) {
    }
}
