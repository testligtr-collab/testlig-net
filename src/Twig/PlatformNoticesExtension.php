<?php

declare(strict_types=1);

namespace App\Twig;

use App\Enum\SitePageStatus;
use App\PlatformSettings\PlatformSettingsProvider;
use App\Repository\SitePageRepository;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Uid\Uuid;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Exposes the site-wide announcement banner and the SuperAdmin-only "maintenance is on" strip.
 */
final class PlatformNoticesExtension extends AbstractExtension
{
    public function __construct(
        private readonly PlatformSettingsProvider $provider,
        private readonly SitePageRepository $pages,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly ClockInterface $clock,
        private readonly Security $security,
    ) {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('platform_notices', $this->notices(...))];
    }

    /**
     * @return array{maintenance: bool, banner: array{text: string, tone: string, href: string|null, link_label: string|null, hash: string}|null}
     */
    public function notices(): array
    {
        $snapshot = $this->provider->get();

        $maintenance = false;
        if ($snapshot->maintenanceEnabled) {
            try {
                $maintenance = $this->security->isGranted('ROLE_SUPER_ADMIN');
            } catch (\Throwable) {
                $maintenance = false;
            }
        }

        $banner = null;
        if ($snapshot->isBannerActiveAt(\DateTimeImmutable::createFromInterface($this->clock->now()))) {
            $href = null;
            $label = null;
            if (null !== $snapshot->bannerLinkPageId) {
                $page = $this->pages->findOneById(Uuid::fromString($snapshot->bannerLinkPageId));
                if (null !== $page && SitePageStatus::Published === $page->getStatus()) {
                    $href = $this->urlGenerator->generate('app_public_page_show', ['slug' => $page->getSlug()]);
                    $label = $page->getTitle();
                }
            }
            $banner = [
                'text' => $snapshot->bannerText,
                'tone' => $snapshot->bannerTone->value,
                'href' => $href,
                'link_label' => $label,
                'hash' => $snapshot->bannerHash(),
            ];
        }

        return ['maintenance' => $maintenance, 'banner' => $banner];
    }
}
