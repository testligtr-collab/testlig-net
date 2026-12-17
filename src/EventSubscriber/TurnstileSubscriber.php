<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Storage\StorageCredentialSource;
use App\Turnstile\LoginFailureTracker;
use App\Turnstile\TurnstilePolicy;
use App\Turnstile\TurnstileVerdict;
use App\Turnstile\TurnstileVerifier;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Twig\Environment;

/**
 * Rejects protected POSTs when Turnstile is on and the token is missing or invalid.
 * Runs before the login firewall so a challenged login never reaches password check.
 */
final class TurnstileSubscriber implements EventSubscriberInterface
{
    public const UNAVAILABLE = 'Güvenlik doğrulaması şu an yapılamadı, birkaç dakika sonra tekrar dene';
    public const REJECTED = 'Güvenlik doğrulaması tamamlanamadı. Sayfayı yenileyip tekrar dene.';

    public function __construct(
        private readonly TurnstilePolicy $policy,
        private readonly TurnstileVerifier $verifier,
        private readonly StorageCredentialSource $credentials,
        private readonly LoginFailureTracker $failures,
        private readonly Environment $twig,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onRequest', 9],
            LoginFailureEvent::class => 'onLoginFailure',
        ];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        if (!$this->policy->postRequired($request)) {
            return;
        }

        $route = (string) $request->attributes->get('_route');
        $token = trim($request->request->getString('cf-turnstile-response'));
        $keys = $this->credentials->turnstile();
        $verdict = $this->verifier->verify(
            $keys['secret_key'],
            $token,
            (string) $request->getClientIp(),
            $this->policy->actionFor($route),
            $this->policy->allowedHostnames($request),
        );
        if (TurnstileVerdict::Accepted === $verdict) {
            return;
        }

        $message = TurnstileVerdict::Unavailable === $verdict ? self::UNAVAILABLE : self::REJECTED;
        $event->setResponse(new Response(
            $this->twig->render('security/turnstile_rejected.html.twig', ['message' => $message]),
            TurnstileVerdict::Unavailable === $verdict ? Response::HTTP_SERVICE_UNAVAILABLE : Response::HTTP_UNPROCESSABLE_ENTITY,
        ));
    }

    public function onLoginFailure(LoginFailureEvent $event): void
    {
        $request = $event->getRequest();
        $this->failures->record(
            (string) $request->request->get('_username', ''),
            (string) $request->getClientIp(),
        );
    }
}
