<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Exception\StudentSavedQuestionException;
use App\Report\StudentSavedQuestions;
use App\Service\StudentProfileManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Görev 91: student saves a finished-result question and reviews Kaydettiklerim.
 */
#[IsGranted('ROLE_STUDENT')]
final class StudentSavedQuestionsController extends AbstractController
{
    private const CSRF = 'saved_question';

    public function __construct(
        private readonly StudentSavedQuestions $saved,
        private readonly StudentProfileManager $profiles,
    ) {
    }

    #[Route('/ogrenci/kaydettiklerim', name: 'app_student_saved_questions', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $user = $this->student();
        if (!$this->profiles->isOnboardingCompleted($user)) {
            return $this->redirectToRoute('app_student_onboarding');
        }
        $subject = mb_substr(trim($request->query->getString('ders')), 0, 80);

        return $this->render('student/saved_questions.html.twig', [
            'saved' => $this->saved->listFor($user, '' === $subject ? null : $subject),
            'subject' => $subject,
            'limit' => StudentSavedQuestions::LIMIT,
        ]);
    }

    #[Route('/ogrenci/kaydettiklerim/kaydet', name: 'app_student_saved_question_save', methods: ['POST'])]
    public function save(Request $request): Response
    {
        $user = $this->readyStudent();
        $this->assertCsrf($request);
        $key = $this->key($request);
        try {
            $this->saved->save($user, $key);
            $this->addFlash('success', 'Soru kaydedildi.');
        } catch (StudentSavedQuestionException $exception) {
            if ('limit' === $exception->getReason()) {
                $this->addFlash('error', 'En fazla '.StudentSavedQuestions::LIMIT.' soru kaydedebilirsin.');

                return $this->redirect($this->back($request, $key));
            }
            throw new NotFoundHttpException();
        }

        return $this->redirect($this->back($request, $key));
    }

    #[Route('/ogrenci/kaydettiklerim/kaldir', name: 'app_student_saved_question_remove', methods: ['POST'])]
    public function remove(Request $request): Response
    {
        $user = $this->readyStudent();
        $this->assertCsrf($request);
        $key = $this->key($request);
        try {
            $this->saved->remove($user, $key);
            $this->addFlash('success', 'Soru kayıtlardan kaldırıldı.');
        } catch (StudentSavedQuestionException) {
            throw new NotFoundHttpException();
        }

        return $this->redirect($this->back($request, $key));
    }

    #[Route('/ogrenci/kaydettiklerim/not', name: 'app_student_saved_question_note', methods: ['POST'])]
    public function note(Request $request): Response
    {
        $user = $this->readyStudent();
        $this->assertCsrf($request);
        $key = $this->key($request);
        try {
            $this->saved->updateNote($user, $key, $request->request->getString('note'));
            $this->addFlash('success', 'Not kaydedildi.');
        } catch (StudentSavedQuestionException $exception) {
            if ('note' === $exception->getReason()) {
                $this->addFlash('error', 'Not en fazla 300 karakter olmalı ve < veya > içeremez.');

                return $this->redirectToRoute('app_student_saved_questions');
            }
            throw new NotFoundHttpException();
        }

        return $this->redirectToRoute('app_student_saved_questions');
    }

    private function student(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    private function readyStudent(): User
    {
        $user = $this->student();
        if (!$this->profiles->isOnboardingCompleted($user)) {
            throw new NotFoundHttpException();
        }

        return $user;
    }

    private function assertCsrf(Request $request): void
    {
        if (!$this->isCsrfTokenValid(self::CSRF, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
    }

    private function key(Request $request): string
    {
        return mb_substr($request->request->getString('key'), 0, 64);
    }

    private function back(Request $request, string $key): string
    {
        $parts = explode(':', $key, 2);
        $code = $parts[0];
        if ('list' === $request->request->getString('donus')) {
            return $this->generateUrl('app_student_saved_questions');
        }
        if (1 === preg_match('/^[a-f0-9]{32}$/', $code)) {
            $position = $parts[1] ?? '1';

            return $this->generateUrl('app_student_test_result', ['code' => $code, '_fragment' => 'soru-'.$position]);
        }

        return $this->generateUrl('app_student_saved_questions');
    }
}
