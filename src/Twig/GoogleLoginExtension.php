<?php

declare(strict_types=1);

namespace App\Twig;

use App\GoogleLogin\GoogleLogin;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class GoogleLoginExtension extends AbstractExtension
{
    public function __construct(
        private readonly GoogleLogin $google,
        private readonly \App\GoogleLogin\GoogleSignup $signup,
    ) {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('google_login_available', function (): bool {
            try {
                return $this->google->isAvailable();
            } catch (\Throwable) {
                return false;
            }
        }), new TwigFunction('google_signup_available', function (): bool {
            try {
                return $this->signup->isOpen();
            } catch (\Throwable) {
                return false;
            }
        })];
    }
}
