<?php

declare(strict_types=1);

namespace App\Service\Navigation;

use App\Navigation\ResolvedMenuFooterLayout;

final class MenuFooterSaveResult
{
    public function __construct(
        public readonly bool $changed,
        public readonly int $version,
        public readonly ResolvedMenuFooterLayout $layout,
    ) {
    }
}
