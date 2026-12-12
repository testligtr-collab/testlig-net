<?php

declare(strict_types=1);

namespace App\PlatformSettings;

final class PlatformSettingsSaveResult
{
    public function __construct(
        public readonly bool $changed,
        public readonly int $version,
        public readonly PlatformSettingsSnapshot $snapshot,
    ) {
    }
}
