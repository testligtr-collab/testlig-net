<?php

declare(strict_types=1);

namespace App\Service\Homepage;

use App\Seo\ResolvedHomepageSeo;

final class HomepageSeoSaveResult
{
    public function __construct(
        public readonly bool $changed,
        public readonly int $version,
        public readonly ResolvedHomepageSeo $resolved,
    ) {
    }
}
