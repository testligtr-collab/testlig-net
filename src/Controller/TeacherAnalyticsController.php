<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Classroom;
use App\Entity\User;
use App\Report\TeacherDeliveryAnalysis;
use App\Report\TeacherStudentProgress;
use App\Service\InstitutionDeliveryReport;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/ogretmen')]
#[IsGranted('ROLE_USER')]
final class TeacherAnalyticsController extends AbstractController
{
    public function __construct(
        private readonly InstitutionDeliveryReport $report,
        private readonly TeacherDeliveryAnalysis $analysis,
        private readonly TeacherStudentProgress $progress,
    ) {
    }

    #[Route('/atamalar/{reference}/analiz', name: 'app_teacher_test_analysis', methods: ['GET'], requirements: ['reference' => '[0-9a-f]{20}'])]
    public function analysis(string $reference): Response
    {
        $delivery = $this->report->deliveryForTeacher($this->account(), strtolower($reference));
        if (null === $delivery) {
            throw new NotFoundHttpException('Not Found');
        }
        $response = $this->render('teacher/test_analysis.html.twig', [
            'reference' => strtolower($reference),
            'analysis' => $this->analysis->forDelivery($delivery),
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    #[Route('/siniflar/{reference}/gelisim', name: 'app_teacher_classroom_progress', methods: ['GET'], requirements: ['reference' => '[0-9a-f]{20}'])]
    public function classroomProgress(string $reference): Response
    {
        $classroom = $this->ownedClassroom($reference);
        $response = $this->render('teacher/classroom_progress.html.twig', [
            'classroom' => $classroom,
            'reference' => strtolower($reference),
            'students' => $this->progress->students($classroom),
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    #[Route('/siniflar/{reference}/gelisim/{student}', name: 'app_teacher_student_progress', methods: ['GET'], requirements: ['reference' => '[0-9a-f]{20}', 'student' => '[0-9a-f]{20}'])]
    public function studentProgress(string $reference, string $student): Response
    {
        $classroom = $this->ownedClassroom($reference);
        $pupil = $this->progress->student($classroom, $student);
        if (!$pupil instanceof User) {
            throw new NotFoundHttpException('Not Found');
        }
        $points = $this->progress->points($classroom, $pupil);
        $response = $this->render('teacher/student_progress.html.twig', [
            'classroom' => $classroom,
            'reference' => strtolower($reference),
            'student_name' => trim($pupil->getFirstName().' '.$pupil->getLastName()),
            'points' => $points,
            'chart' => $this->chart($points),
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    private function ownedClassroom(string $reference): Classroom
    {
        $classroom = $this->report->teacherClassroom($this->account(), strtolower($reference));
        if (!$classroom instanceof Classroom) {
            throw new NotFoundHttpException('Not Found');
        }

        return $classroom;
    }

    /**
     * @param list<array{title: string, percent: string, value: int, at: string}> $points
     *
     * @return array{polyline: string, dots: list<array{x: int, y: int, value: int}>}
     */
    private function chart(array $points): array
    {
        $count = \count($points);
        $dots = [];
        $pairs = [];
        foreach ($points as $index => $point) {
            $x = 1 === $count ? 160 : 16 + (int) round($index * (288 / max(1, $count - 1)));
            $y = 104 - (int) round($point['value'] * 0.88);
            $dots[] = ['x' => $x, 'y' => $y, 'value' => $point['value']];
            $pairs[] = $x.','.$y;
        }

        return ['polyline' => implode(' ', $pairs), 'dots' => $dots];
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
