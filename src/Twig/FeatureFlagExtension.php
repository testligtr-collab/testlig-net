<?php

declare(strict_types=1);

namespace App\Twig;

use App\FeatureFlag\FeatureFlag;
use App\FeatureFlag\FeatureFlags;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Exposes {@see FeatureFlags} to templates so links to switched-off modules are never printed.
 *
 * Usage: {% if feature_enabled('news') %}...{% endif %}
 */
final class FeatureFlagExtension extends AbstractExtension
{
    public function __construct(
        private readonly FeatureFlags $flags,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('feature_enabled', $this->isEnabled(...)),
        ];
    }

    public function isEnabled(string $key): bool
    {
        $flag = FeatureFlag::tryFrom($key);
        if (!$flag instanceof FeatureFlag) {
            throw new \InvalidArgumentException(\sprintf('Unknown feature flag "%s".', $key));
        }

        return $this->flags->isEnabled($flag);
    }
}
