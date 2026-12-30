<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\User;
use App\Legal\LegalConsentRecorder;
use App\Legal\LegalDocumentVersions;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * A signed-in user who has not accepted the current terms of use and privacy notice
 * is sent to the consent page on their next page view. The result is cached in the session
 * per text version, so the database is asked once per version.
 */
final class LegalConsentGateSubscriber implements EventSubscriberInterface
{
    public const SESSION_OK = '_legal_consent_ok';
    public const SESSION_RETURN = '_legal_consent_return';

    /** Routes that must stay reachable before consent (the texts themselves, the consent page, sign-out). */
    private const OPEN_ROUTES = [
        'app_account_legal_consent',
        'app_logout',
        'app_legal_privacy',
        'app_legal_terms',
        'app_legal_cookies',
        'app_legal_children',
        'app_legal_content_license',
        'app_interactive_play',
    ];

    public function __construct(
        private readonly Security $security,
        private readonly LegalConsentRecorder $recorder,
        private readonly LegalDocumentVersions $versions,
        private readonly UrlGeneratorInterface $urls,
        #[Autowire('%app.legal_consent_gate%')]
        private readonly bool $enabled,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // After the firewall (priority 8) so the user is known.
        return [KernelEvents::REQUEST => ['onRequest', 0]];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$this->enabled || !$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        if (!$this->isPageView($request)) {
            return;
        }
        $route = (string) $request->attributes->get('_route', '');
        if ('' === $route || str_starts_with($route, '_') || \in_array($route, self::OPEN_ROUTES, true)) {
            return;
        }
        $user = $this->security->getUser();
        // "Rol olarak gez" demo accounts are browsed read only by a Super Admin: nothing to accept.
        if (!$user instanceof User || $user->isDemo() || !$request->hasSession()) {
            return;
        }
        $session = $request->getSession();
        $signature = $this->versions->signature();
        if ($session->get(self::SESSION_OK) === $signature) {
            return;
        }
        if ($this->recorder->hasAcceptedCurrent($user)) {
            $session->set(self::SESSION_OK, $signature);

            return;
        }
        $path = $request->getRequestUri();
        if (self::isSafeReturnPath($path)) {
            $session->set(self::SESSION_RETURN, $path);
        }
        $event->setResponse(new RedirectResponse($this->urls->generate('app_account_legal_consent')));
    }

    public static function isSafeReturnPath(string $path): bool
    {
        return 1 === preg_match('#^/(?![/\\\\])[^\s]*$#', $path) && \strlen($path) <= 512;
    }

    private function isPageView(Request $request): bool
    {
        if (!$request->isMethod('GET') || $request->isXmlHttpRequest()) {
            return false;
        }

        return \in_array('text/html', $request->getAcceptableContentTypes(), true)
            || [] === $request->getAcceptableContentTypes();
    }
}
