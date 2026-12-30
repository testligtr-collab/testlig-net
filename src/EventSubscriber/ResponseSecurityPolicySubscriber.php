<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Controller\InteractivePlayController;
use App\Security\ContentSecurityPolicy;
use App\Turnstile\TurnstilePolicy;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Final HTML header policy. Runs after the path cache subscribers.
 *
 * Indexable routes are an explicit allowlist. Every other HTML response is noindex.
 * Symfony's debug-only DisallowRobotsIndexingListener stays disabled so / is not stamped in tests.
 */
final class ResponseSecurityPolicySubscriber implements EventSubscriberInterface
{
    public const HSTS = 'max-age=31536000';

    public const NONCE_ATTRIBUTE = '_csp_nonce';

    /** @var list<string> */
    public const INDEXABLE_ROUTES = [
        'app_home',
        'app_legal_privacy',
        'app_legal_terms',
        'app_legal_cookies',
        'app_legal_children',
        'app_legal_content_license',
        'app_public_catalog',
        'app_public_catalog_grade',
        'app_public_catalog_subject',
        'app_public_catalog_unit',
        'app_public_qna_index',
        'app_public_qna_show',
        'app_blog_index',
        'app_blog_show',
        'app_public_page_show',
    ];

    public function __construct(
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
        private readonly TurnstilePolicy $turnstile,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onRequest', 512],
            KernelEvents::RESPONSE => ['onResponse', -2048],
        ];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $event->getRequest()->attributes->set(self::NONCE_ATTRIBUTE, bin2hex(random_bytes(16)));
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $response = $event->getResponse();
        $request = $event->getRequest();
        // HSTS: browsers that saw the site over HTTPS never try plain HTTP again. Production only;
        // subdomains are not included because they are not all known to be HTTPS.
        if ('prod' === $this->environment && $request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', self::HSTS);
        }
        $html = $this->isHtml($response);
        if (!$html && !$response->isRedirection()) {
            return;
        }

        if ($this->isIndexable($request, $response)) {
            $response->headers->remove('X-Robots-Tag');
        } else {
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        }
        $playDocument = $html && $this->isInteractivePlayDocument($request, $response);
        $response->headers->set('X-Frame-Options', $playDocument ? 'SAMEORIGIN' : 'DENY');
        if (!$html) {
            return;
        }

        if (!$response->headers->has('Referrer-Policy')) {
            $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        }

        if ($playDocument) {
            $response->headers->set('Content-Security-Policy', InteractivePlayController::CSP);
            $response->headers->set('X-Content-Type-Options', 'nosniff');
            $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()');

            return;
        }

        $nonce = $request->attributes->get(self::NONCE_ATTRIBUTE);
        if (!\is_string($nonce) || 1 !== preg_match('/^[a-f0-9]{32}$/', $nonce)) {
            $nonce = bin2hex(random_bytes(16));
        }

        $response->headers->set('Content-Security-Policy', ContentSecurityPolicy::header(
            $nonce,
            'prod' === $this->environment && $request->isSecure(),
            $this->turnstile->widgetRequired($request),
        ));
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()');
    }

    private function isIndexable(Request $request, Response $response): bool
    {
        $route = $request->attributes->get('_route');

        return $response->isSuccessful()
            && \is_string($route)
            && \in_array($route, self::INDEXABLE_ROUTES, true);
    }

    private function isHtml(Response $response): bool
    {
        $type = strtolower((string) $response->headers->get('Content-Type'));

        return str_starts_with($type, 'text/html');
    }

    private function isInteractivePlayDocument(Request $request, Response $response): bool
    {
        return $response->isSuccessful()
            && 'app_interactive_play' === $request->attributes->get('_route');
    }
}
