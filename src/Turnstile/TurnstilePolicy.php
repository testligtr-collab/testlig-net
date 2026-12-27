<?php

declare(strict_types=1);

namespace App\Turnstile;

use App\FeatureFlag\FeatureFlag;
use App\FeatureFlag\FeatureFlags;
use App\Repository\StorageConnectionProbeRepository;
use App\Storage\StorageCredentialSource;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;

/**
 * Decides when Turnstile is required and which hostnames a token may name.
 */
final class TurnstilePolicy
{
    /** @var list<string> */
    public const PROTECTED_ROUTES = [
        'app_register_flow',
        'app_register_google_complete',
        'app_teacher_application',
        'app_institution_application',
        'app_forgot_password_request',
        'app_resend_verification',
        'app_support_new',
        'app_feedback_new',
        'app_student_qna_new',
        'app_contact',
    ];

    public function __construct(
        private readonly FeatureFlags $flags,
        private readonly StorageCredentialSource $credentials,
        private readonly StorageConnectionProbeRepository $probes,
        private readonly LoginFailureTracker $failures,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->flags->isEnabled(FeatureFlag::BotProtection) && $this->keysReady();
    }

    public function keysReady(): bool
    {
        $keys = $this->credentials->turnstile();

        return $keys['saved']
            && !$keys['reentry']
            && '' !== $keys['site_key']
            && '' !== $keys['secret_key']
            && $this->probes->succeeded('turnstile');
    }

    public function widgetRequired(Request $request): bool
    {
        if (!$this->isEnabled()) {
            return false;
        }
        $route = $request->attributes->get('_route');
        if (!\is_string($route)) {
            return false;
        }
        if ('app_login' === $route) {
            $username = $request->request->getString('_username');
            if ('' === $username && $request->hasSession()) {
                $last = $request->getSession()->get('_security.last_username', '');
                $username = \is_string($last) ? $last : '';
            }

            return $this->failures->requiresChallenge($username, (string) $request->getClientIp());
        }

        return \in_array($route, self::PROTECTED_ROUTES, true);
    }

    public function postRequired(Request $request): bool
    {
        if (!$request->isMethod('POST') || !$this->isEnabled()) {
            return false;
        }

        return $this->widgetRequired($request);
    }

    public function actionFor(string $route): string
    {
        return match ($route) {
            'app_login' => 'login',
            'app_register_flow' => 'register',
            'app_register_google_complete' => 'register',
            'app_teacher_application' => 'teacher_application',
            'app_institution_application' => 'institution_application',
            'app_forgot_password_request' => 'forgot_password',
            'app_resend_verification' => 'resend_verification',
            'app_support_new' => 'support',
            'app_feedback_new' => 'feedback',
            'app_student_qna_new' => 'qna_question',
            'app_contact' => 'contact',
            default => 'form',
        };
    }

    /**
     * @return list<string>
     */
    public function allowedHostnames(Request $request): array
    {
        $hosts = ['testlig.net', 'www.testlig.net'];
        if ('prod' !== $this->environment) {
            $hosts[] = strtolower($request->getHost());
        }

        return array_values(array_unique($hosts));
    }

    public function siteKey(): string
    {
        return $this->isEnabled() ? $this->credentials->turnstile()['site_key'] : '';
    }
}
