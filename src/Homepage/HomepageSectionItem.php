<?php

declare(strict_types=1);

namespace App\Homepage;

/**
 * Resolved view item for one registered homepage section.
 */
final class HomepageSectionItem
{
    public function __construct(
        public readonly string $key,
        public readonly ?string $domId,
        public readonly string $title,
        public readonly string $description,
        public readonly int $position,
        public readonly bool $visible,
        public readonly bool $canReorder,
        public readonly bool $canHide,
        public readonly bool $defaultVisible,
        public readonly ?string $lockNote,
    ) {
    }
}
