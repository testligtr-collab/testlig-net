<?php

declare(strict_types=1);

namespace App\Twig;

use App\Turnstile\TurnstilePolicy;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class TurnstileExtension extends AbstractExtension
{
    public function __construct(
        private readonly TurnstilePolicy $policy,
        private readonly RequestStack $requests,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('turnstile_widget', $this->widget(...), ['is_safe' => ['html']]),
        ];
    }

    public function widget(string $action): string
    {
        $request = $this->requests->getCurrentRequest();
        if (null === $request || !$this->policy->widgetRequired($request)) {
            return '';
        }
        $siteKey = $this->policy->siteKey();
        if ('' === $siteKey) {
            return '';
        }

        $nonce = $request->attributes->get('_csp_nonce');
        $nonceAttr = \is_string($nonce) ? ' nonce="'.htmlspecialchars($nonce, \ENT_QUOTES).'"' : '';
        $safeAction = htmlspecialchars($action, \ENT_QUOTES);
        $safeKey = htmlspecialchars($siteKey, \ENT_QUOTES);

        return '<div class="turnstile-slot" data-testid="turnstile-widget">'
            .'<noscript><p class="flash flash-error" role="alert">Bu formu göndermek için JavaScript gerekiyor</p></noscript>'
            .'<div class="cf-turnstile" data-sitekey="'.$safeKey.'" data-action="'.$safeAction.'" data-language="tr" data-appearance="interaction-only"></div>'
            .'<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer'.$nonceAttr.'></script>'
            .'</div>';
    }
}
