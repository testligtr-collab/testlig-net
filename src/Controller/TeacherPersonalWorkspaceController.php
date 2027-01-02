<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Institution;
use App\Entity\User;
use App\Enum\InstitutionStatus;
use App\Security\AdminAuthorization;
use App\Service\InstitutionWorkspaceGate;
use App\Service\InvitationCodeDigestHasher;
use App\Service\PersonalWorkspace\PersonalTeacherWorkspace;
use App\Service\PersonalWorkspace\PersonalWorkspaceException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Görev 83: teacher panel entry to the teacher's own classes and question bank.
 * The workspace itself runs on the existing institution screens (/kurum).
 */
#[Route('/ogretmen')]
#[IsGranted('ROLE_USER')]
final class TeacherPersonalWorkspaceController extends AbstractController
{
    public function __construct(
        private readonly PersonalTeacherWorkspace $workspaces,
        private readonly InstitutionWorkspaceGate $gate,
        private readonly InvitationCodeDigestHasher $hasher,
        private readonly AdminAuthorization $adminAuthorization,
    ) {
    }

    #[Route('/kisisel-siniflarim', name: 'app_teacher_personal_workspace', methods: ['GET', 'POST'])]
    public function workspace(Request $request): Response
    {
        $teacher = $this->teacher();
        $workspace = $this->workspaces->find($teacher);
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('teacher_personal_workspace_open', $request->request->getString('_token'))) {
                throw new AccessDeniedHttpException('Geçersiz istek.');
            }
            try {
                $workspace = $this->workspaces->open($teacher);
            } catch (PersonalWorkspaceException $exception) {
                $this->addFlash('error', $exception->getMessage());

                return $this->redirectToRoute('app_teacher_personal_workspace');
            }
            $this->addFlash('success', 'Kişisel sınıfların hazır. İlk sınıfını oluşturabilirsin.');
        }
        if ($workspace instanceof Institution && InstitutionStatus::Suspended === $workspace->getStatus()) {
            return $this->render('teacher/personal_workspace_closed.html.twig', [
                'purge_after' => $workspace->getClosurePurgeAfter(),
            ]);
        }
        if ($workspace instanceof Institution) {
            return $this->enter($teacher, $workspace, 'app_institution_classrooms');
        }

        return $this->render('teacher/personal_workspace.html.twig', [
            'can_open' => $this->workspaces->canOpen($teacher),
            'max_classrooms' => PersonalTeacherWorkspace::MAX_CLASSROOMS,
            'max_students' => PersonalTeacherWorkspace::MAX_STUDENTS,
        ]);
    }

    #[Route('/soru-bankasi', name: 'app_teacher_question_bank', methods: ['GET'])]
    public function questionBank(): Response
    {
        $teacher = $this->teacher();
        $workspace = $this->workspaces->find($teacher);
        $platform = $this->adminAuthorization->canViewQuestionBank($teacher);
        if ($workspace instanceof Institution && InstitutionStatus::Active !== $workspace->getStatus()) {
            $workspace = null;
        }
        if ($workspace instanceof Institution && !$platform) {
            return $this->enter($teacher, $workspace, 'app_institution_question_bank');
        }

        return $this->render('teacher/question_bank_hub.html.twig', [
            'has_workspace' => $workspace instanceof Institution,
            'can_open' => $this->workspaces->canOpen($teacher),
            'platform' => $platform,
        ]);
    }

    #[Route('/soru-bankasi/kisisel', name: 'app_teacher_question_bank_personal', methods: ['GET'])]
    public function personalBank(): Response
    {
        $teacher = $this->teacher();
        $workspace = $this->workspaces->find($teacher);
        if (!$workspace instanceof Institution || InstitutionStatus::Active !== $workspace->getStatus()) {
            return $this->redirectToRoute('app_teacher_personal_workspace');
        }

        return $this->enter($teacher, $workspace, 'app_institution_question_bank');
    }

    /** Öğretmen menüsündeki “Testler”: havuz yetkisi olan platform testlerine, diğer öğretmenler kendi kişisel testlerine gider. */
    #[Route('/testler', name: 'app_teacher_tests', methods: ['GET'])]
    public function tests(): Response
    {
        $teacher = $this->teacher();
        if ($this->adminAuthorization->canViewTestBank($teacher)) {
            return $this->redirectToRoute('app_admin_tests');
        }
        $workspace = $this->workspaces->find($teacher);
        if (!$workspace instanceof Institution || InstitutionStatus::Active !== $workspace->getStatus()) {
            $this->addFlash('info', 'Testlerini kişisel sınıflarında hazırlarsın. Önce kişisel sınıflarını aç.');

            return $this->redirectToRoute('app_teacher_personal_workspace');
        }

        return $this->enter($teacher, $workspace, 'app_institution_tests');
    }

    #[Route('/kisisel-siniflarim/ayarlar', name: 'app_teacher_personal_workspace_settings', methods: ['GET'])]
    public function settings(): Response
    {
        $workspace = $this->workspaces->find($this->teacher());
        if (!$workspace instanceof Institution || InstitutionStatus::Active !== $workspace->getStatus()) {
            return $this->redirectToRoute('app_teacher_personal_workspace');
        }

        return $this->render('teacher/personal_workspace_settings.html.twig', [
            'name' => $workspace->getName(),
            'purge_days' => PersonalTeacherWorkspace::PURGE_AFTER_DAYS,
        ]);
    }

    #[Route('/kisisel-siniflarim/kapat', name: 'app_teacher_personal_workspace_close', methods: ['POST'])]
    public function close(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('teacher_personal_workspace_close', $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Geçersiz istek.');
        }
        if ('1' !== $request->request->getString('confirm')) {
            $this->addFlash('error', 'Kapatmak için onay kutusunu işaretle.');

            return $this->redirectToRoute('app_teacher_personal_workspace_settings');
        }
        try {
            $purgeAfter = $this->workspaces->close($this->teacher());
        } catch (PersonalWorkspaceException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectToRoute('app_teacher_personal_workspace');
        }
        $this->addFlash('success', 'Kişisel alanın kapatıldı. '.$purgeAfter->setTimezone(new \DateTimeZone('Europe/Istanbul'))->format('d.m.Y').' tarihine kadar yeniden açabilirsin.');

        return $this->redirectToRoute('app_teacher_personal_workspace');
    }

    #[Route('/kisisel-siniflarim/yeniden-ac', name: 'app_teacher_personal_workspace_reopen', methods: ['POST'])]
    public function reopen(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('teacher_personal_workspace_reopen', $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Geçersiz istek.');
        }
        try {
            $this->workspaces->reopen($this->teacher());
            $this->addFlash('success', 'Kişisel alanın yeniden açıldı.');
        } catch (PersonalWorkspaceException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_teacher_personal_workspace');
    }

    private function enter(User $teacher, Institution $workspace, string $route): Response
    {
        $this->gate->select($teacher, $this->hasher->workspaceReference('institution', $workspace->getId()));

        return $this->redirectToRoute($route);
    }

    private function teacher(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException('Bu sayfaya erişilemiyor.');
        }

        return $user;
    }
}
