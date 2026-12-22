<?php

declare(strict_types=1);

namespace App\Twig;

use App\FeatureFlag\FeatureFlag;
use App\FeatureFlag\FeatureFlags;
use App\Service\Navigation\MenuFooterLayoutResolver;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Single source of the visitor-facing main navigation shared by every public
 * site shell (homepage, public pages, catalog, legal).
 */
final class PublicNavExtension extends AbstractExtension
{
    /**
     * @var list<array{id: string, label: string, route: string|null, prefix: string|null}>
     */
    private const ITEMS = [
        ['id' => 'home', 'label' => 'Ana Sayfa', 'route' => 'app_home', 'prefix' => null],
        ['id' => 'catalog', 'label' => 'Sınıflar', 'route' => 'app_public_catalog', 'prefix' => 'app_public_catalog'],
        ['id' => 'news', 'label' => 'Haberler', 'route' => 'app_news_index', 'prefix' => 'app_news_'],
    ];

    public function __construct(
        private readonly RequestStack $requests,
        private readonly ?MenuFooterLayoutResolver $layoutResolver = null,
        private readonly ?FeatureFlags $featureFlags = null,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('public_nav_items', $this->forCurrentRequest(...)),
        ];
    }

    /**
     * @return list<array{id: string, label: string, route: string|null, url: string|null, current: bool}>
     */
    public function forCurrentRequest(): array
    {
        $request = $this->requests->getMainRequest();
        $route = $request?->attributes->get('_route');
        $currentRoute = \is_string($route) ? $route : null;

        if (null !== $this->layoutResolver) {
            $slug = $request?->attributes->get('slug');

            return $this->visible($this->layoutResolver->resolve()->headerNavItems(
                $currentRoute,
                \is_string($slug) ? $slug : null,
            ));
        }

        return $this->visible(self::items($currentRoute));
    }

    /**
     * Hides entries that point at a module the SuperAdmin switched off (M32 feature flags).
     *
     * @param list<array{id: string, label: string, route: string|null, url: string|null, current: bool}> $items
     *
     * @return list<array{id: string, label: string, route: string|null, url: string|null, current: bool}>
     */
    private function visible(array $items): array
    {
        if (null === $this->featureFlags) {
            return $items;
        }
        $items = $this->featureFlags->filterLinks($items);
        if ($this->featureFlags->isEnabled(FeatureFlag::HighSchool)) {
            return $items;
        }

        return array_values(array_filter($items, static function (array $item): bool {
            $url = \is_string($item['url'] ?? null) ? $item['url'] : '';
            $label = mb_strtolower((string) ($item['label'] ?? ''), 'UTF-8');

            return 1 !== preg_match('#/dersler/(9|10|11|12)(/|$|\?)|[?&]kademe=lise\b#', $url) && 'lise' !== $label;
        }));
    }

    /**
     * @return list<array{id: string, label: string, route: string|null, url: string|null, current: bool}>
     */
    public static function items(?string $currentRoute): array
    {
        $items = [];
        foreach (self::ITEMS as $item) {
            $prefix = $item['prefix'];
            $current = null !== $currentRoute && (
                null === $prefix
                    ? $currentRoute === $item['route']
                    : str_starts_with($currentRoute, $prefix)
            );
            $items[] = [
                'id' => $item['id'],
                'label' => $item['label'],
                'route' => $item['route'],
                'url' => null,
                'current' => $current,
            ];
        }

        return $items;
    }
}
