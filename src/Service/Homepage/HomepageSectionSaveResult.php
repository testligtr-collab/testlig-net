<?php

declare(strict_types=1);

namespace App\Service\Homepage;

use App\Homepage\ResolvedHomepageSections;

final class HomepageSectionSaveResult
{
    public function __construct(
        public readonly bool $changed,
        public readonly int $version,
        public readonly ResolvedHomepageSections $resolved,
    ) {
    }
}
