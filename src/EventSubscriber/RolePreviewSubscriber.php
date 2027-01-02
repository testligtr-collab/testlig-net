<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Dto\SecurityAuditContext;
use App\Entity\User;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\RolePreview\RolePreviewRole;
use App\Service\SecurityAuditRecorder;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Http\Event\SwitchUserEvent;
use Symfony\Component\Security\Http\SecurityEvents;

/**
 * "Rol olarak gez" guard rails:
 *  - read only: while browsing as a demo account every write request is refused
 *    (except changing the demo student's grade and logging out);
 *  - every switch in and out is written to the security audit log.
 */
final class RolePreviewSubscriber implements EventSubscriberInterface
{
    public const FLASH = 'role_preview';

    /** Routes that may POST while previewing. */
    private const WRITE_ALLOWED_ROUTES = ['app_role_preview_grade', 'app_logout'];

    public function __construct(
        private readonly TokenStorageInterface $tokens,
        private readonly SecurityAuditRecorder $audit,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // After the firewall (priority 8) so the switched token is in place.
            KernelEvents::REQUEST => ['blockWrites', 0],
            SecurityEvents::SWITCH_USER => 'recordSwitch',
        ];
    }

    public function blockWrites(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || !$this->tokens->getToken() instanceof SwitchUserToken) {
            return;
        }
        $request = $event->getRequest();
        if (\in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return;
        }
        if (\in_array($request->attributes->getString('_route'), self::WRITE_ALLOWED_ROUTES, true)) {
            return;
        }

        $session = $request->hasSession() ? $request->getSession() : null;
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add(self::FLASH, 'Önizlemede kaydedilmez. Bu işlemi denemek için gerçek bir hesap kullan.');
        }
        $event->setResponse(new RedirectResponse($this->safeBack($request), 303));
    }

    public function recordSwitch(SwitchUserEvent $event): void
    {
        $token = $event->getToken();
        $target = $event->getTargetUser();
        // Entering: the event carries the new SwitchUserToken (original user inside it).
        // Exiting: the event carries the restored original token; the target is the admin again.
        $exiting = !$token instanceof SwitchUserToken;
        $actor = $exiting ? $target : $token->getOriginalToken()->getUser();
        $subject = $exiting ? null : $target;
        if (!$actor instanceof User) {
            return;
        }
        $role = $subject instanceof User ? RolePreviewRole::forUser($subject) : null;

        $this->audit->record(new SecurityAuditContext(
            action: $exiting ? SecurityAuditAction::RolePreviewEnded : SecurityAuditAction::RolePreviewStarted,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $actor,
            subjectUser: $subject instanceof User ? $subject : null,
            metadata: ['source' => 'role_preview', 'reason' => null === $role ? 'exit' : $role->value],
        ));
    }

    private function safeBack(Request $request): string
    {
        $referer = (string) $request->headers->get('referer', '');
        $host = $request->getSchemeAndHttpHost();
        if ('' !== $referer && str_starts_with($referer, $host.'/')) {
            return $referer;
        }

        return '/';
    }
}
