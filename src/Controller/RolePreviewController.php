<?php

declare(strict_types=1);

namespace App\Controller;

use App\Controller\Admin\AdminBaseController;
use App\Entity\User;
use App\Enum\GradeLevel;
use App\RolePreview\DemoAccountProvisioner;
use App\RolePreview\RolePreviewRole;
use App\Security\PostLoginDestinationResolver;
use App\Service\ActiveVerifiedUserPolicy;
use App\Service\Admin\AdminNavBuilder;
use App\Service\StudentProfileManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;

/**
 * "Rol olarak gez" (Hüseyin, 30.12.2026): an active, verified Super Admin browses the panels as a
 * demo account, read only. The switch itself is Symfony's switch_user (?_rol_onizleme=…),
 * guarded by RolePreviewVoter; writes are refused by RolePreviewSubscriber.
 */
final class RolePreviewController extends AdminBaseController
{
    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly ActiveVerifiedUserPolicy $policy,
        private readonly DemoAccountProvisioner $demos,
        private readonly PostLoginDestinationResolver $destinations,
        private readonly StudentProfileManager $profiles,
        private readonly TokenStorageInterface $tokens,
        private readonly UrlGeneratorInterface $urls,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('/yonetim/rol-olarak-gez', name: 'app_admin_role_preview', methods: ['GET'])]
    public function index(): Response
    {
        $this->requireSuperAdmin();

        return $this->renderAdmin('admin/role_preview/index.html.twig', [
            'roles' => RolePreviewRole::cases(),
            'grades' => $this->selectableGrades(),
            'current_grade' => ($this->demos->studentGrade() ?? DemoAccountProvisioner::DEFAULT_GRADE)->value,
        ]);
    }

    #[Route('/yonetim/rol-olarak-gez/{role}', name: 'app_admin_role_preview_start', methods: ['POST'], requirements: ['role' => '[a-z]+'])]
    public function start(Request $request, string $role): Response
    {
        $this->requireSuperAdmin();
        if (!$this->isCsrfTokenValid('role_preview', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $previewRole = RolePreviewRole::tryFrom($role) ?? throw new NotFoundHttpException();

        $demo = $this->demos->ensure($previewRole, (string) $request->getClientIp(), $this->requireActorUser());
        if (RolePreviewRole::Student === $previewRole) {
            $grade = $this->gradeFrom($request);
            if (null !== $grade) {
                $this->demos->setStudentGrade($grade);
            }
        }

        $target = $this->destinations->resolve($demo, null)->location($this->urls);
        $separator = str_contains($target, '?') ? '&' : '?';

        return $this->redirect($target.$separator.'_rol_onizleme='.rawurlencode($demo->getNormalizedEmail()));
    }

    /** Grade switcher in the preview bar (the one write allowed while previewing). */
    #[Route('/hesabim/rol-onizleme/sinif', name: 'app_role_preview_grade', methods: ['POST'])]
    public function grade(Request $request): Response
    {
        $token = $this->tokens->getToken();
        $original = $token instanceof SwitchUserToken ? $token->getOriginalToken()->getUser() : null;
        $current = $token?->getUser();
        if (!$original instanceof User || !$this->policy->isActiveVerifiedSuperAdmin($original)
            || !$current instanceof User || RolePreviewRole::Student !== RolePreviewRole::forUser($current)) {
            throw $this->createAccessDeniedException();
        }
        if (!$this->isCsrfTokenValid('role_preview_grade', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $grade = $this->gradeFrom($request);
        if (null !== $grade) {
            $this->demos->setStudentGrade($grade);
        }

        return $this->redirectToRoute('app_student_dashboard');
    }

    private function requireSuperAdmin(): void
    {
        $user = $this->getUser();
        if (!$user instanceof User || $user->isDemo() || !$this->policy->isActiveVerifiedSuperAdmin($user)) {
            throw $this->createAccessDeniedException();
        }
    }

    private function gradeFrom(Request $request): ?GradeLevel
    {
        $grade = GradeLevel::tryFrom($request->request->getInt('sinif'));

        return null !== $grade && \in_array($grade, $this->selectableGrades(), true) ? $grade : null;
    }

    /** @return list<GradeLevel> */
    private function selectableGrades(): array
    {
        return array_values(array_filter(GradeLevel::cases(), fn (GradeLevel $g): bool => $this->profiles->isGradeSelectable($g)));
    }
}
