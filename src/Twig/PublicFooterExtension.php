<?php

declare(strict_types=1);

namespace App\Twig;

use App\Service\Navigation\MenuFooterLayoutResolver;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Exposes resolved, shell-aware footer column links to the shared public footer templates.
 */
final class PublicFooterExtension extends AbstractExtension
{
    public function __construct(
        private readonly MenuFooterLayoutResolver $layoutResolver,
        private readonly RequestStack $requests,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('public_footer_columns', $this->columnsForShell(...)),
            new TwigFunction('public_footer_in_page_homepage', $this->isHomepageRoute(...)),
        ];
    }

    /**
     * @return array<string, list<array{key: string, label: string, route: string|null, fragment: string|null, url: string|null}>>
     */
    public function columnsForShell(string $shell): array
    {
        return $this->layoutResolver->resolve()->footerColumnsForShell($shell);
    }

    public function isHomepageRoute(): bool
    {
        $route = $this->requests->getMainRequest()?->attributes->get('_route');

        return 'app_home' === $route || 'app_ui_preview_homepage_new' === $route;
    }
}
