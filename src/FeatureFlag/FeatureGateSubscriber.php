<?php

declare(strict_types=1);

namespace App\FeatureFlag;

use App\Entity\User;
use App\Service\ActiveVerifiedUserPolicy;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Twig\Environment;

/**
 * The one place that enforces {@see RequiresFeature}: when the module's flag is OFF, the real
 * controller never runs. Modules that show an information page answer GET/HEAD with 200 and
 * everything else with 403; modules that vanish answer with a plain 404.
 */
final class FeatureGateSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly FeatureFlags $flags,
        private readonly Environment $twig,
        private readonly Security $security,
        private readonly ActiveVerifiedUserPolicy $actors,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::CONTROLLER => ['onController', 0]];
    }

    public function onController(ControllerEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        foreach ($event->getAttributes(RequiresFeature::class) as $attribute) {
            if ($this->flags->isEnabled($attribute->feature)) {
                continue;
            }
            if ($attribute->superAdminPreview && $this->isSuperAdmin()) {
                continue;
            }

            $flag = $attribute->feature;
            if (!$flag->showsInformationPage()) {
                throw new NotFoundHttpException('Bu bölüm kapalı.');
            }

            $response = $this->informationPage($flag, $event->getRequest());
            $event->setController(static fn (): Response => $response);

            return;
        }
    }

    private function isSuperAdmin(): bool
    {
        $user = $this->security->getUser();

        return $user instanceof User && $this->actors->isActiveVerifiedSuperAdmin($user);
    }

    private function informationPage(FeatureFlag $flag, Request $request): Response
    {
        $readOnly = $request->isMethodSafe();
        $response = new Response(
            $this->twig->render('feature_disabled.html.twig', [
                'title' => $flag->closedTitle(),
                'message' => $flag->closedMessage(),
            ]),
            $readOnly ? Response::HTTP_OK : Response::HTTP_FORBIDDEN,
        );
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
