<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\PlatformSettings\PlatformSettingsProvider;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Twig\Environment;

/**
 * Answers every non-exempt request with 503 while platform maintenance mode is on.
 *
 * Runs after the security firewall (priority 8) so a SuperAdmin session is known and
 * bypasses the lock. Settings are read through the fail-open provider, so a database
 * or cache failure can never lock the site.
 *
 * Payment provider webhooks (`/webhook/`) stay exempt: a payment completed during maintenance must still
 * be recorded, and the webhook ingress does its own signature verification.
 */
final class MaintenanceModeSubscriber implements EventSubscriberInterface
{
    private const RETRY_AFTER_SECONDS = 600;

    /** @var list<string> path prefixes that are always served */
    private const EXEMPT_PREFIXES = ['/yonetim', '/webhook/', '/build/', '/assets/', '/images/', '/favicon', '/_wdt', '/_profiler'];

    /** @var list<string> routes that are exempt as an exact path or with a sub-path */
    private const EXEMPT_EXACT_OR_SUBPATH = ['/giris', '/cikis', '/health', '/robots.txt'];

    public function __construct(
        private readonly PlatformSettingsProvider $settings,
        private readonly Security $security,
        private readonly Environment $twig,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onRequest', 4]];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $path = $event->getRequest()->getPathInfo();
        if ($this->isExempt($path)) {
            return;
        }

        $snapshot = $this->settings->get();
        if (!$snapshot->maintenanceEnabled) {
            return;
        }

        try {
            if ($this->security->isGranted('ROLE_SUPER_ADMIN')) {
                return;
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Maintenance mode could not check the session role.', ['exception' => $e]);
        }

        try {
            $content = $this->twig->render('maintenance.html.twig', ['message' => $snapshot->effectiveMaintenanceMessage()]);
        } catch (\Throwable $e) {
            $this->logger->error('Maintenance page failed to render.', ['exception' => $e]);
            $content = '<!DOCTYPE html><html lang="tr"><head><meta charset="UTF-8"><meta name="robots" content="noindex"><title>Bakım</title></head><body><p>Testlig kısa bir bakımda. Lütfen birazdan tekrar deneyin.</p></body></html>';
        }

        $response = new Response($content, Response::HTTP_SERVICE_UNAVAILABLE, ['Content-Type' => 'text/html; charset=UTF-8']);
        $response->headers->set('Retry-After', (string) self::RETRY_AFTER_SECONDS);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $event->setResponse($response);
    }

    private function isExempt(string $path): bool
    {
        foreach (self::EXEMPT_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }
        foreach (self::EXEMPT_EXACT_OR_SUBPATH as $exempt) {
            if ($path === $exempt || str_starts_with($path, $exempt.'/')) {
                return true;
            }
        }

        return false;
    }
}
