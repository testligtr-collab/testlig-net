<?php

declare(strict_types=1);

namespace App\Twig;

use App\Enum\SiteCmsKind;
use App\FeatureFlag\FeatureFlags;
use App\Repository\SiteCmsItemRepository;
use App\Service\Contact\ContactSupportResolver;
use App\Service\Navigation\MenuFooterLayoutResolver;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Exposes resolved, shell-aware footer column links and homepage Yakında slots
 * (Hakkımızda from menu/footer layout, Yardım from contact/support settings).
 */
final class PublicFooterExtension extends AbstractExtension
{
    public function __construct(
        private readonly MenuFooterLayoutResolver $layoutResolver,
        private readonly ContactSupportResolver $contactSupport,
        private readonly RequestStack $requests,
        private readonly ?FeatureFlags $featureFlags = null,
        private readonly ?SiteCmsItemRepository $siteCmsItems = null,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('public_footer_columns', $this->columnsForShell(...)),
            new TwigFunction('public_footer_in_page_homepage', $this->isHomepageRoute(...)),
            new TwigFunction('public_footer_yakinda', $this->yakindaSlots(...)),
            new TwigFunction('public_footer_cms_links', $this->cmsLinks(...)),
        ];
    }

    /**
     * Published footer CMS links. Empty when none are published.
     *
     * @return list<array{title: string, href: string}>
     */
    public function cmsLinks(): array
    {
        if (null === $this->siteCmsItems) {
            return [];
        }
        $links = [];
        foreach ($this->siteCmsItems->listPublished(SiteCmsKind::Footer) as $item) {
            $href = $item->getHref();
            if (null === $href || '' === $href) {
                continue;
            }
            $links[] = ['title' => $item->getTitle(), 'href' => $href];
        }

        return $links;
    }

    /**
     * @return array<string, list<array{key: string, label: string, route: string|null, fragment: string|null, url: string|null}>>
     */
    public function columnsForShell(string $shell): array
    {
        $columns = $this->layoutResolver->resolve()->footerColumnsForShell($shell);
        if (null === $this->featureFlags) {
            return $columns;
        }

        // Links to switched-off modules (M32 feature flags) are never printed.
        foreach ($columns as $name => $links) {
            $columns[$name] = $this->featureFlags->filterLinks($links);
        }

        return $columns;
    }

    public function isHomepageRoute(): bool
    {
        $route = $this->requests->getMainRequest()?->attributes->get('_route');

        return 'app_home' === $route || 'app_ui_preview_homepage_new' === $route;
    }

    /**
     * Homepage Yakında column: About from menu/footer layout, Help from #257 contact settings.
     *
     * @return array{about_url: string|null, help_url: string|null}
     */
    public function yakindaSlots(): array
    {
        $layout = $this->layoutResolver->resolve();
        $contact = $this->contactSupport->resolve();

        return [
            'about_url' => $layout->hasAboutLink() ? $layout->aboutPageUrl : null,
            'help_url' => $contact->hasHelpLink() ? $contact->helpPageUrl : null,
        ];
    }
}
