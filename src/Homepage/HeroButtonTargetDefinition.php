<?php

declare(strict_types=1);

namespace App\Homepage;

/**
 * A single code-registered safe internal destination for a hero slide button.
 *
 * The URL is always generated on the server from either a named route or a fixed
 * homepage fragment. Fragment targets may declare the homepage section they point
 * at; when that section is hidden through the section layout, the button is
 * suppressed instead of producing a dead link.
 */
final readonly class HeroButtonTargetDefinition
{
    public function __construct(
        public string $key,
        public string $label,
        public ?string $route = null,
        public ?string $fragment = null,
        public ?string $sectionKey = null,
    ) {
    }
}
