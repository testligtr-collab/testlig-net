<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Classroom;
use App\Entity\User;
use App\Repository\StudentNoteRepository;
use App\Service\InstitutionDeliveryReport;
use App\Service\StudentProfileManager;
use App\StudentNote\StudentNoteException;
use App\StudentNote\StudentNoteManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * M07: teacher writes notes to students of a class they teach; the student reads them.
 * Institution leadership writes from the institution panel (InstitutionWorkspaceController).
 */
final class StudentNoteController extends AbstractController
{
    public function __construct(
        private readonly StudentNoteManager $manager,
        private readonly StudentNoteRepository $notes,
        private readonly InstitutionDeliveryReport $teacherScope,
        private readonly StudentProfileManager $profiles,
    ) {
    }

    #[Route('/ogretmen/siniflar/{reference}/notlar', name: 'app_teacher_student_notes', methods: ['GET', 'POST'], requirements: ['reference' => '[0-9a-f]{20}'])]
    #[IsGranted('ROLE_USER')]
    public function teacher(Request $request, string $reference): Response
    {
        $actor = $this->account();
        $classroom = $this->teacherScope->teacherClassroom($actor, strtolower($reference));
        if (!$classroom instanceof Classroom) {
            throw new NotFoundHttpException('Not Found');
        }
        if ($request->isMethod('POST')) {
            $this->handleWrite($request, $actor, $classroom);

            return $this->redirectToRoute('app_teacher_student_notes', ['reference' => strtolower($reference)]);
        }

        return $this->render('teacher/student_notes.html.twig', [
            'classroom' => $classroom,
            'reference' => strtolower($reference),
            'students' => $this->manager->students($classroom),
            'notes' => $this->notes->forClassroom($classroom, $actor),
        ]);
    }

    #[Route('/ogrenci/ogretmen-notlari', name: 'app_student_notes', methods: ['GET'])]
    #[IsGranted('ROLE_STUDENT')]
    public function student(): Response
    {
        $user = $this->account();
        if (!$this->profiles->isOnboardingCompleted($user)) {
            return $this->redirectToRoute('app_student_onboarding');
        }
        $response = $this->render('student/notes.html.twig', [
            'notes' => $this->manager->readForStudent($user),
        ]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    private function handleWrite(Request $request, User $actor, Classroom $classroom): void
    {
        if (!$this->isCsrfTokenValid('student_note_write', $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Geçersiz istek.');
        }
        try {
            $this->manager->write($actor, $classroom, strtolower($request->request->getString('student')), $request->request->getString('body'));
            $this->addFlash('success', 'Not öğrenciye gönderildi.');
        } catch (StudentNoteException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }
    }

    private function account(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }
}
