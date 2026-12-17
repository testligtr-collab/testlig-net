<?php

declare(strict_types=1);

namespace App\FeatureFlag;

use App\PlatformSettings\PlatformSettingsProvider;

/**
 * Single read API for feature flags (controllers' gate, Twig, and a future mobile API).
 * Reads the shared platform settings snapshot; the provider already fails open, so a
 * database or cache failure leaves public modules available and keeps bot protection off.
 */
final class FeatureFlags
{
    public function __construct(
        private readonly PlatformSettingsProvider $settings,
    ) {
    }

    public function isEnabled(FeatureFlag $flag): bool
    {
        return $this->settings->get()->isFeatureEnabled($flag);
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
