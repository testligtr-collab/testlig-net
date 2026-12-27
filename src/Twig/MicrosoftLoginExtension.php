<?php

declare(strict_types=1);

namespace App\Twig;

use App\GoogleLogin\GoogleSignup;
use App\MicrosoftLogin\MicrosoftLogin;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class MicrosoftLoginExtension extends AbstractExtension
{
    public function __construct(
        private readonly MicrosoftLogin $microsoft,
        private readonly GoogleSignup $signup,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('microsoft_login_available', function (): bool {
                try {
                    return $this->microsoft->isAvailable();
                } catch (\Throwable) {
                    return false;
                }
            }),
            new TwigFunction('microsoft_signup_available', function (): bool {
                try {
                    return $this->signup->isOpen(GoogleSignup::MICROSOFT);
                } catch (\Throwable) {
                    return false;
                }
            }),
        ];
    }
}
