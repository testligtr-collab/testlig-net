<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Exception\InstitutionTestAssignmentException;
use App\Http\LenientInt;
use App\Service\InstitutionClassroomTestAssigner;
use App\Service\InstitutionDeliveryReport;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/ogretmen')]
#[IsGranted('ROLE_USER')]
final class TeacherClassroomController extends AbstractController
{
    public function __construct(
        private readonly \App\Report\DeliveryResultExport $resultExport,
        private readonly InstitutionDeliveryReport $report,
        private readonly InstitutionClassroomTestAssigner $assigner,
        private readonly \App\Assessment\ManualGrading\TeacherGradingQueue $grading,
        private readonly \App\GuestExam\ExamCodeEntry $examCodes,
        private readonly \App\FeatureFlag\FeatureFlags $featureFlags,
    ) {
    }

    #[Route('/siniflarim', name: 'app_teacher_classrooms', methods: ['GET'])]
    public function index(): Response
    {
        $classrooms = $this->report->teacherClassrooms($this->account());
        if ([] === $classrooms) {
            throw new NotFoundHttpException('Not Found');
        }

        return $this->render('teacher/classrooms.html.twig', [
            'classrooms' => $classrooms,
        ]);
    }

    #[Route('/siniflar/{reference}/ata', name: 'app_teacher_test_assign', methods: ['POST'], requirements: ['reference' => '[0-9a-f]{20}'])]
    public function assign(Request $request, string $reference): Response
    {
        if (!$this->isCsrfTokenValid('teacher_test_assign', $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Geçersiz istek.');
        }
        $actor = $this->account();
        $institution = $this->report->teacherInstitution($actor, $reference);
        if (null === $institution) {
            throw new NotFoundHttpException('Not Found');
        }
        try {
            $this->assigner->createDraft(
                $actor,
                $institution,
                $request->request->getString('assessment'),
                $reference,
                $request->request->getString('opens_at'),
                $request->request->getString('closes_at'),
                $request->request->getString('instructions'),
            );
        } catch (InstitutionTestAssignmentException $exception) {
            if ('not_found' === $exception->getReason() || 'forbidden' === $exception->getReason()) {
                throw new NotFoundHttpException('Not Found');
            }
            $this->addFlash('error', match ($exception->getReason()) {
                'empty_class' => 'Bu sınıfta sınava atanabilecek aktif öğrenci bulunmuyor.',
                'overlap' => 'Bu sınıf ve dönem için bu testin açık bir ataması zaten var.',
                'window' => 'Başlangıç, bitişten önce olmalıdır.',
                default => 'Bu test sınıfa atanamıyor.',
            });

            return $this->redirectToRoute('app_teacher_classrooms');
        }
        $this->addFlash('success', 'Atama taslak olarak kaydedildi.');

        return $this->redirectToRoute('app_teacher_classrooms');
    }

    #[Route('/atamalar/{reference}/etkinlestir', name: 'app_teacher_test_activate', methods: ['POST'], requirements: ['reference' => '[0-9a-f]{20}'])]
    public function activate(Request $request, string $reference): Response
    {
        return $this->transition($request, $reference, 'teacher_test_activate', true);
    }

    #[Route('/atamalar/{reference}/kapat', name: 'app_teacher_test_close', methods: ['POST'], requirements: ['reference' => '[0-9a-f]{20}'])]
    public function close(Request $request, string $reference): Response
    {
        return $this->transition($request, $reference, 'teacher_test_close', false);
    }

    #[Route('/atamalar/{reference}/sonuclar', name: 'app_teacher_test_results', methods: ['GET'], requirements: ['reference' => '[0-9a-f]{20}'])]
    public function results(Request $request, string $reference): Response
    {
        $actor = $this->account();
        $delivery = $this->report->deliveryForTeacher($actor, strtolower($reference));
        if (null === $delivery) {
            throw new NotFoundHttpException('Not Found');
        }
        $page = $this->report->result($actor, $delivery, LenientInt::get($request->query, 'page', 1));
        if (null === $page) {
            throw new NotFoundHttpException('Not Found');
        }

        $codeExam = null;
        if ($this->featureFlags->isEnabled(\App\FeatureFlag\FeatureFlag::CodeExam) && $this->examCodes->supports($delivery)) {
            $active = $this->examCodes->activeFor($delivery);
            $codeExam = [
                'code' => null !== $active && $this->examCodes->isOpen($delivery) ? $active->getCode() : null,
                'open' => $this->examCodes->isOpen($delivery),
                'results' => $this->examCodes->resultsFor($delivery),
            ];
        }

        return $this->render('teacher/test_results.html.twig', [
            'reference' => strtolower($reference),
            'report' => $page,
            'code_exam' => $codeExam,
            'pending_grades' => $this->grading->pendingCount($delivery),
        ]);
    }

    #[Route('/atamalar/{reference}/puanlama', name: 'app_teacher_test_grading', methods: ['GET'], requirements: ['reference' => '[0-9a-f]{20}'])]
    public function grading(string $reference): Response
    {
        $actor = $this->account();
        $delivery = $this->report->deliveryForTeacher($actor, strtolower($reference));
        if (null === $delivery) {
            throw new NotFoundHttpException('Not Found');
        }
        $response = $this->render('teacher/test_grading.html.twig', [
            'reference' => strtolower($reference),
            'title' => $delivery->getAssessment()->getCode(),
            'items' => $this->grading->pendingFor($actor, $delivery),
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    #[Route('/atamalar/{reference}/puanlama/{score}', name: 'app_teacher_test_grade', methods: ['POST'], requirements: ['reference' => '[0-9a-f]{20}', 'score' => '[0-9a-f-]{36}'])]
    public function grade(Request $request, string $reference, string $score): Response
    {
        if (!$this->isCsrfTokenValid('teacher_test_grade', $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Geçersiz istek.');
        }
        $actor = $this->account();
        $delivery = $this->report->deliveryForTeacher($actor, strtolower($reference));
        if (null === $delivery) {
            throw new NotFoundHttpException('Not Found');
        }
        try {
            $this->grading->grade($actor, $delivery, $score, $request->request->getString('points'));
            $this->addFlash('success', 'Puan kaydedildi.');
        } catch (\App\Exception\AssessmentScoringException $exception) {
            if (\App\Enum\AssessmentScoringFailureReason::InvalidInput === $exception->getReason()) {
                $this->addFlash('error', 'Puan 0 ile sorunun puanı arasında olmalıdır.');
            } else {
                throw new NotFoundHttpException('Not Found');
            }
        }

        return $this->redirectToRoute('app_teacher_test_grading', ['reference' => strtolower($reference)]);
    }

    #[Route('/atamalar/{reference}/sinav-kodu', name: 'app_teacher_exam_code_issue', methods: ['POST'], requirements: ['reference' => '[0-9a-f]{20}'])]
    public function issueExamCode(Request $request, string $reference): Response
    {
        return $this->changeExamCode($request, $reference, true);
    }

    #[Route('/atamalar/{reference}/sinav-kodu/kapat', name: 'app_teacher_exam_code_revoke', methods: ['POST'], requirements: ['reference' => '[0-9a-f]{20}'])]
    public function revokeExamCode(Request $request, string $reference): Response
    {
        return $this->changeExamCode($request, $reference, false);
    }

    private function changeExamCode(Request $request, string $reference, bool $issue): Response
    {
        if (!$this->isCsrfTokenValid('teacher_exam_code', $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Geçersiz istek.');
        }
        $actor = $this->account();
        $delivery = $this->report->deliveryForTeacher($actor, strtolower($reference));
        if (null === $delivery) {
            throw new NotFoundHttpException('Not Found');
        }
        if ($issue) {
            if (!$this->examCodes->isOpen($delivery)) {
                $this->addFlash('error', 'Sınav kodu yalnız açık bir atama için verilebilir.');
            } else {
                try {
                    $code = $this->examCodes->issue($actor, $delivery);
                    $this->addFlash('success', 'Sınav kodu hazır: '.$code->getCode());
                } catch (\App\GuestExam\GuestExamException $exception) {
                    $this->addFlash('error', $exception->getMessage());
                }
            }
        } else {
            $this->examCodes->revoke($actor, $delivery);
            $this->addFlash('success', 'Sınav kodu kapatıldı. Kodla yeni giriş yapılamaz.');
        }

        return $this->redirectToRoute('app_teacher_test_results', ['reference' => strtolower($reference)]);
    }

    #[Route('/atamalar/{reference}/sonuclar.xlsx', name: 'app_teacher_test_results_xlsx', methods: ['GET'], requirements: ['reference' => '[0-9a-f]{20}'])]
    public function resultsXlsx(string $reference): Response
    {
        $delivery = $this->report->deliveryForTeacher($this->account(), strtolower($reference));
        if (null === $delivery) {
            throw new NotFoundHttpException('Not Found');
        }
        $export = $this->report->export($this->account(), $delivery);
        if (null === $export) {
            throw new NotFoundHttpException('Not Found');
        }

        return $this->resultExport->xlsxResponse($export['page'], $export['students']);
    }

    #[Route('/atamalar/{reference}/sonuclar/yazdir', name: 'app_teacher_test_results_print', methods: ['GET'], requirements: ['reference' => '[0-9a-f]{20}'])]
    public function resultsPrint(string $reference): Response
    {
        $delivery = $this->report->deliveryForTeacher($this->account(), strtolower($reference));
        if (null === $delivery) {
            throw new NotFoundHttpException('Not Found');
        }
        $export = $this->report->export($this->account(), $delivery);
        if (null === $export) {
            throw new NotFoundHttpException('Not Found');
        }

        return $this->render('report/delivery_print.html.twig', [
            'report' => $export['page'],
            'students' => $export['students'],
            'back_url' => $this->generateUrl('app_teacher_test_results', ['reference' => strtolower($reference)]),
        ]);
    }

    private function transition(Request $request, string $reference, string $csrf, bool $activate): Response
    {
        if (!$this->isCsrfTokenValid($csrf, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Geçersiz istek.');
        }
        $actor = $this->account();
        $delivery = $this->report->deliveryForTeacher($actor, strtolower($reference));
        if (null === $delivery) {
            throw new NotFoundHttpException('Not Found');
        }
        try {
            if ($activate) {
                $this->assigner->activate($actor, $delivery->getInstitution(), $reference);
            } else {
                $this->assigner->close($actor, $delivery->getInstitution(), $reference);
            }
        } catch (InstitutionTestAssignmentException $exception) {
            if ('not_found' === $exception->getReason() || 'forbidden' === $exception->getReason()) {
                throw new NotFoundHttpException('Not Found');
            }
            $this->addFlash('error', 'empty_class' === $exception->getReason()
                ? 'Bu sınıfta sınava atanabilecek aktif öğrenci bulunmuyor.'
                : 'Bu atama güncellenemiyor.');

            return $this->redirectToRoute('app_teacher_classrooms');
        }
        $this->addFlash('success', $activate ? 'Test sınıfa açıldı.' : 'Atama kapatıldı.');

        return $this->redirectToRoute('app_teacher_classrooms');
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
