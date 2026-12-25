<?php

declare(strict_types=1);

namespace App\Controller;

use App\Attendance\AttendanceManager;
use App\Entity\Classroom;
use App\Entity\User;
use App\Enum\AttendanceStatus;
use App\Service\InstitutionDeliveryReport;
use App\Service\InstitutionWorkspaceGate;
use App\Service\StudentProfileManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * M06 yoklama: teacher of the class or institution leadership takes it; the student sees their own.
 */
#[IsGranted('ROLE_USER')]
final class AttendanceController extends AbstractController
{
    public function __construct(
        private readonly AttendanceManager $attendance,
        private readonly InstitutionDeliveryReport $teacherScope,
        private readonly InstitutionWorkspaceGate $gate,
        private readonly StudentProfileManager $profiles,
    ) {
    }

    #[Route('/ogretmen/siniflar/{reference}/yoklama', name: 'app_teacher_attendance', methods: ['GET', 'POST'], requirements: ['reference' => '[0-9a-f]{20}'])]
    public function teacher(Request $request, string $reference): Response
    {
        $classroom = $this->teacherScope->teacherClassroom($this->account(), strtolower($reference));
        if (!$classroom instanceof Classroom) {
            throw new NotFoundHttpException('Not Found');
        }

        return $this->sheet($request, $classroom, 'teacher/attendance.html.twig', 'app_teacher_attendance', strtolower($reference), []);
    }

    #[Route('/kurum/siniflar/{reference}/yoklama', name: 'app_institution_attendance', methods: ['GET', 'POST'], requirements: ['reference' => '[0-9a-f]{20}'])]
    public function institution(Request $request, string $reference): Response
    {
        $decision = $this->gate->resolve($this->account());
        if (InstitutionWorkspaceGate::PANEL !== $decision->outcome || null === $decision->selected) {
            throw new AccessDeniedHttpException('Bu sayfaya erişilemiyor.');
        }
        $selected = $decision->selected;
        $classroom = $this->attendance->institutionClassroom($selected->getInstitution(), $reference);
        if (!$classroom instanceof Classroom) {
            throw new NotFoundHttpException('Not Found');
        }

        return $this->sheet($request, $classroom, 'institution/attendance.html.twig', 'app_institution_attendance', strtolower($reference), [
            'nav' => 'classrooms',
            'institution_name' => $selected->getInstitution()->getName(),
            'role_label' => InstitutionWorkspaceGate::roleLabel($selected->getRole()->value),
            'can_switch' => \count($decision->options) > 1,
            'options' => $decision->options,
        ]);
    }

    #[Route('/ogrenci/devamsizligim', name: 'app_student_attendance', methods: ['GET'])]
    #[IsGranted('ROLE_STUDENT')]
    public function student(): Response
    {
        $user = $this->account();
        if (!$this->profiles->isOnboardingCompleted($user)) {
            return $this->redirectToRoute('app_student_onboarding');
        }

        return $this->render('student/attendance.html.twig', ['summary' => $this->attendance->forStudent($user)]);
    }

    /**
     * @param array<string, mixed> $frame
     */
    private function sheet(Request $request, Classroom $classroom, string $template, string $route, string $reference, array $frame): Response
    {
        $day = $this->attendance->day($request->isMethod('POST') ? $request->request->getString('day') : $request->query->getString('tarih'));
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('attendance_save', $request->request->getString('_token'))) {
                throw new AccessDeniedHttpException('Geçersiz istek.');
            }
            /** @var array<string, string> $statuses */
            $statuses = array_map('strval', $request->request->all('status'));
            $saved = $this->attendance->save($this->account(), $classroom, $day, $statuses);
            $this->addFlash('success', \sprintf('%s yoklaması kaydedildi (%d öğrenci).', $day->format('d.m.Y'), $saved));

            return $this->redirectToRoute($route, ['reference' => $reference, 'tarih' => $day->format('Y-m-d')]);
        }

        return $this->render($template, $frame + [
            'classroom' => $classroom,
            'reference' => $reference,
            'day' => $day,
            'rows' => $this->attendance->sheet($classroom, $day),
            'statuses' => AttendanceStatus::cases(),
            'route' => $route,
        ]);
    }

    private function account(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException('Bu sayfaya erişilemiyor.');
        }

        return $user;
    }
}
