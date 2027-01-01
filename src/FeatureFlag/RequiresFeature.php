<?php

declare(strict_types=1);

namespace App\FeatureFlag;

/**
 * Marks a controller class or action as belonging to a switchable module. The single
 * {@see FeatureGateSubscriber} enforces it on kernel.controller; controllers never branch themselves.
 *
 * superAdminPreview: an active, verified Super Admin still passes while the flag is OFF, so the
 * admin preview of the module keeps working before launch. Nobody else gets in.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD)]
final readonly class RequiresFeature
{
    public function __construct(
        public FeatureFlag $feature,
        public bool $superAdminPreview = false,
    ) {
    }
}
