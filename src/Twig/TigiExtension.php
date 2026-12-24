<?php

declare(strict_types=1);

namespace App\Twig;

use App\Tigi\TigiWidgetPresenter;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class TigiExtension extends AbstractExtension
{
    public function __construct(
        private readonly TigiWidgetPresenter $widget,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('tigi_widget', $this->payload(...)),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function payload(): ?array
    {
        return $this->widget->payload();
    }
}
