<?php

declare(strict_types=1);

namespace App\Twig;

use App\Service\Panel\PanelNavBuilder;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class PanelExtension extends AbstractExtension
{
    public function __construct(private readonly PanelNavBuilder $navBuilder)
    {
    }

    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('panel_nav', $this->navBuilder->build(...)),
        ];
    }
}
