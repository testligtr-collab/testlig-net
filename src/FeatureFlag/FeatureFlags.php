<?php

declare(strict_types=1);

namespace App\FeatureFlag;

use App\PlatformSettings\PlatformSettingsProvider;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Single read API for feature flags (controllers' gate, Twig, and a future mobile API).
 * Reads the shared platform settings snapshot; the provider already fails open, so a
 * database or cache failure leaves public modules available and keeps bot protection off.
 */
final class FeatureFlags
{
    public function __construct(
        private readonly PlatformSettingsProvider $settings,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment = 'prod',
    ) {
    }

    public function isEnabled(FeatureFlag $flag): bool
    {
        $snapshot = $this->settings->get();
        if (\array_key_exists($flag->value, $snapshot->featureFlags)) {
            return $snapshot->featureFlags[$flag->value];
        }
        if (
            FeatureFlag::InteractiveCatalog === $flag
            && \in_array($this->environment, ['dev', 'test'], true)
        ) {
            return true;
        }

        return $flag->defaultEnabled();
    }

    /**
     * True unless the route belongs to a flag that is currently switched off.
     */
    public function isRouteEnabled(?string $route): bool
    {
        $flag = FeatureFlag::forRoute($route);

        return null === $flag || $this->isEnabled($flag);
    }

    /**
     * Drops links whose named route belongs to a switched-off module. Page links (route null) stay.
     *
     * @template T of array<string, mixed>
     *
     * @param list<T> $links
     *
     * @return list<T>
     */
    public function filterLinks(array $links): array
    {
        return array_values(array_filter(
            $links,
            function (array $link): bool {
                $route = $link['route'] ?? null;

                return $this->isRouteEnabled(\is_string($route) ? $route : null);
            },
        ));
    }
}
