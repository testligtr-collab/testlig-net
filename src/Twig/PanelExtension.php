<?php

declare(strict_types=1);

namespace App\Twig;

use App\Service\Panel\PanelNavBuilder;
use App\Service\Panel\PanelShellLayout;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class PanelExtension extends AbstractExtension
{
    public function __construct(
        private readonly PanelNavBuilder $navBuilder,
        private readonly PanelShellLayout $shellLayout,
    ) {
    }

    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('panel_nav', $this->navBuilder->build(...)),
            new TwigFunction('panel_shell_layout', $this->shellLayout->resolve(...)),
            new TwigFunction('admin_shell_chrome', $this->shellLayout->adminChrome(...)),
        ];
    }
}
