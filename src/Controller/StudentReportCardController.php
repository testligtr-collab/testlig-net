<?php

declare(strict_types=1);

namespace App\Controller;

use App\Attendance\AttendanceManager;
use App\Entity\Classroom;
use App\Entity\User;
use App\Report\StudentReportCard;
use App\Service\InstitutionDeliveryReport;
use App\Service\InstitutionWorkspaceGate;
use App\Service\ParentLinkQuery;
use App\Service\StudentProfileManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Öğrenci karnesi: the student, the linked parent, the class teacher and institution leadership
 * read it; each route resolves the student through the viewer's own scope only.
 */
#[IsGranted('ROLE_USER')]
final class StudentReportCardController extends AbstractController
{
    public function __construct(
        private readonly StudentReportCard $reportCard,
        private readonly StudentProfileManager $profiles,
        private readonly ParentLinkQuery $parents,
        private readonly InstitutionDeliveryReport $teacherScope,
        private readonly InstitutionWorkspaceGate $gate,
        private readonly AttendanceManager $attendance,
    ) {
    }

    #[Route('/ogrenci/karnem', name: 'app_student_report_card', methods: ['GET'])]
    #[IsGranted('ROLE_STUDENT')]
    public function student(Request $request): Response
    {
        $user = $this->account();
        if (!$this->profiles->isOnboardingCompleted($user)) {
            return $this->redirectToRoute('app_student_onboarding');
        }

        return $this->private($this->render('student/report_card.html.twig', [
            'card' => $this->reportCard->build($user, $this->periodKey($request)),
            'periods' => $this->reportCard->periodChoices(),
        ]));
    }

    #[Route('/ogrenci/karnem/yazdir', name: 'app_student_report_card_print', methods: ['GET'])]
    #[IsGranted('ROLE_STUDENT')]
    public function studentPrint(Request $request): Response
    {
        $user = $this->account();
        $key = $this->periodKey($request);

        return $this->print('Karnem', [$this->reportCard->build($user, $key)], $this->generateUrl('app_student_report_card', ['donem' => $key]));
    }

    #[Route('/veli/cocuk/{reference}/karne', name: 'app_parent_child_report_card', methods: ['GET'], requirements: ['reference' => '[a-f0-9]{20}'])]
    #[IsGranted('ROLE_PARENT')]
    public function parent(Request $request, string $reference): Response
    {
        $student = $this->parents->studentForParent($this->account(), $reference);
        if (!$student instanceof User) {
            throw new NotFoundHttpException('Not Found');
        }

        return $this->private($this->render('parent/child_report_card.html.twig', [
            'card' => $this->reportCard->build($student, $this->periodKey($request)),
            'periods' => $this->reportCard->periodChoices(),
            'child_reference' => $reference,
        ]));
    }

    #[Route('/veli/cocuk/{reference}/karne/yazdir', name: 'app_parent_child_report_card_print', methods: ['GET'], requirements: ['reference' => '[a-f0-9]{20}'])]
    #[IsGranted('ROLE_PARENT')]
    public function parentPrint(Request $request, string $reference): Response
    {
        $student = $this->parents->studentForParent($this->account(), $reference);
        if (!$student instanceof User) {
            throw new NotFoundHttpException('Not Found');
        }
        $key = $this->periodKey($request);

        return $this->print('Karne', [$this->reportCard->build($student, $key)], $this->generateUrl('app_parent_child_report_card', ['reference' => $reference, 'donem' => $key]));
    }

    #[Route('/ogretmen/siniflar/{reference}/karneler', name: 'app_teacher_report_cards', methods: ['GET'], requirements: ['reference' => '[0-9a-f]{20}'])]
    public function teacher(Request $request, string $reference): Response
    {
        $classroom = $this->teacherScope->teacherClassroom($this->account(), strtolower($reference));
        if (!$classroom instanceof Classroom) {
            throw new NotFoundHttpException('Not Found');
        }

        return $this->classroomPrint($request, $classroom, $this->generateUrl('app_teacher_classrooms'));
    }

    #[Route('/kurum/siniflar/{reference}/karneler', name: 'app_institution_report_cards', methods: ['GET'], requirements: ['reference' => '[0-9a-f]{20}'])]
    public function institution(Request $request, string $reference): Response
    {
        $decision = $this->gate->resolve($this->account());
        if (InstitutionWorkspaceGate::PANEL !== $decision->outcome || null === $decision->selected) {
            throw new AccessDeniedHttpException('Bu sayfaya erişilemiyor.');
        }
        $classroom = $this->attendance->institutionClassroom($decision->selected->getInstitution(), $reference);
        if (!$classroom instanceof Classroom) {
            throw new NotFoundHttpException('Not Found');
        }

        return $this->classroomPrint($request, $classroom, $this->generateUrl('app_institution_classroom', ['reference' => strtolower($reference)]));
    }

    private function classroomPrint(Request $request, Classroom $classroom, string $backUrl): Response
    {
        $key = $this->periodKey($request);
        $cards = [];
        foreach ($this->reportCard->classroomStudents($classroom) as $student) {
            $cards[] = $this->reportCard->build($student, $key);
        }

        return $this->print($classroom->getName().' — karneler', $cards, $backUrl);
    }

    /**
     * @param list<array<string, mixed>> $cards
     */
    private function print(string $title, array $cards, string $backUrl): Response
    {
        return $this->private($this->render('report/report_card_print.html.twig', [
            'title' => $title,
            'cards' => $cards,
            'back_url' => $backUrl,
        ]));
    }

    private function periodKey(Request $request): string
    {
        $key = $request->query->getString('donem');

        return \in_array($key, ['bu-donem', 'gecen-donem', 'tumu'], true) ? $key : 'bu-donem';
    }

    private function private(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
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
