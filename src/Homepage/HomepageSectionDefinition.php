<?php

declare(strict_types=1);

namespace App\Homepage;

/**
 * Immutable code-registered definition for one homepage section.
 *
 * Only registered section definitions may render on the public homepage;
 * templates are never derived from persisted rows or request input.
 */
final class HomepageSectionDefinition
{
    public function __construct(
        public readonly string $key,
        public readonly ?string $domId,
        public readonly string $title,
        public readonly string $description,
        public readonly string $template,
        public readonly bool $canReorder,
        public readonly bool $canHide,
        public readonly bool $defaultVisible,
        public readonly ?string $lockNote,
    ) {
    }
}
