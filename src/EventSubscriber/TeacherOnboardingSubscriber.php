<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\User;
use App\Enum\UserRole;
use App\Service\ActiveVerifiedUserPolicy;
use App\Service\TeacherProfessionalProfileManager;
use App\Repository\SubjectRepository;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Sends a teacher who has not chosen a school (or suggestion) and a teaching kind to the
 * professional profile once. Location JSON endpoints and the profile page itself stay open.
 */
final class TeacherOnboardingSubscriber implements EventSubscriberInterface
{
    private const PROFILE_ROUTE = 'app_teacher_profile';
    private const OPEN_ROUTES = ['app_teacher_profile', 'app_teacher_profile_locations'];

    public function __construct(
        private readonly TokenStorageInterface $tokenStorage,
        private readonly TeacherProfessionalProfileManager $profiles,
        private readonly ActiveVerifiedUserPolicy $activeVerifiedUsers,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly ?SubjectRepository $subjects = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onKernelRequest', 0]];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || !$event->getRequest()->isMethod('GET')) {
            return;
        }

        $request = $event->getRequest();
        $route = $request->attributes->get('_route');
        if (!\is_string($route) || \in_array($route, self::OPEN_ROUTES, true)) {
            return;
        }
        $path = $request->getPathInfo();
        if (!str_starts_with($path, '/ogretmen') && '/calisma-alani' !== $path && !str_starts_with($path, '/calisma-alani/')) {
            return;
        }

        $user = $this->tokenStorage->getToken()?->getUser();
        if (!$user instanceof User) {
            return;
        }
        $roles = $user->getRoles();
        $teacher = \in_array(UserRole::Teacher->value, $roles, true)
            || \in_array(UserRole::ExpertTeacher->value, $roles, true)
            || \in_array(UserRole::HeadTeacher->value, $roles, true);
        $privileged = \in_array(UserRole::Admin->value, $roles, true)
            || \in_array(UserRole::SuperAdmin->value, $roles, true)
            || \in_array(UserRole::Moderator->value, $roles, true)
            || \in_array(UserRole::InstitutionManager->value, $roles, true);
        if (!$teacher || $privileged || !$this->activeVerifiedUsers->isActiveAndVerified($user)) {
            return;
        }

        if ($this->profiles->needsFirstLogin($user) && $this->catalogOpen()) {
            $event->setResponse(new RedirectResponse($this->urlGenerator->generate(self::PROFILE_ROUTE)));
        }
    }

    /**
     * The first-login form needs at least one active subject. While the catalog is empty the
     * form cannot be completed, so the workspace stays open instead of looping on the profile.
     */
    private function catalogOpen(): bool
    {
        return !$this->subjects instanceof SubjectRepository || [] !== $this->subjects->findActiveOrdered();
    }
}
