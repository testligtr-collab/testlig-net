<?php

declare(strict_types=1);

namespace App\Service\Homepage;

use App\Homepage\ResolvedHeroSlides;

final class HeroSlideSaveResult
{
    public function __construct(
        public readonly bool $changed,
        public readonly int $version,
        public readonly ResolvedHeroSlides $resolved,
    ) {
    }
}
