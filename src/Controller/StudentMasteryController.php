<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Report\StudentMasteryQuery;
use App\Report\StudentMistakeNotebook;
use App\Service\ParentLinkQuery;
use App\Service\StudentProfileManager;
use App\Time\UtcInstant;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Görev 84 PR B: "Eksik konularım" for the student and the linked parent.
 */
final class StudentMasteryController extends AbstractController
{
    public function __construct(
        private readonly StudentMasteryQuery $mastery,
        private readonly StudentProfileManager $profiles,
        private readonly ParentLinkQuery $parents,
        private readonly StudentMistakeNotebook $mistakes,
    ) {
    }

    #[Route('/ogrenci/eksik-konularim', name: 'app_student_gaps', methods: ['GET'])]
    #[IsGranted('ROLE_STUDENT')]
    public function student(): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }
        if (!$this->profiles->isOnboardingCompleted($user)) {
            return $this->redirectToRoute('app_student_onboarding');
        }

        return $this->render('student/gaps.html.twig', [
            'report' => $this->mastery->forStudent($user->getId()),
            'weak_below' => StudentMasteryQuery::WEAK_BELOW,
            'min_questions' => StudentMasteryQuery::MIN_QUESTIONS,
        ]);
    }

    #[Route('/ogrenci/yanlislarim', name: 'app_student_mistakes', methods: ['GET'])]
    #[IsGranted('ROLE_STUDENT')]
    public function mistakes(Request $request): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }
        if (!$this->profiles->isOnboardingCompleted($user)) {
            return $this->redirectToRoute('app_student_onboarding');
        }
        $subject = mb_substr(trim($request->query->getString('ders')), 0, 80);
        $dueOnly = '1' === $request->query->getString('tekrar');

        return $this->render('student/mistakes.html.twig', [
            'notebook' => $this->mistakes->forStudent($user, '' === $subject ? null : $subject, $dueOnly),
            'subject' => $subject,
            'due_only' => $dueOnly,
            'attempt_limit' => StudentMistakeNotebook::ATTEMPT_LIMIT,
        ]);
    }

    #[Route('/ogrenci/yanlislarim/tekrar-coz', name: 'app_student_mistake_retry', methods: ['POST'])]
    #[IsGranted('ROLE_STUDENT')]
    public function retryMistake(Request $request): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }
        if (!$this->isCsrfTokenValid('mistake-retry', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $subject = mb_substr(trim($request->request->getString('ders')), 0, 80);
        $query = '' === $subject ? [] : ['ders' => $subject];
        if ('1' === $request->request->getString('tekrar')) {
            $query['tekrar'] = '1';
        }
        $back = $this->generateUrl('app_student_mistakes', $query);
        $key = mb_substr($request->request->getString('key'), 0, 64);
        $choice = $request->request->get('choice');
        if (!\is_string($choice) || !ctype_digit($choice)) {
            $this->addFlash('error', 'Önce bir seçenek işaretle.');

            return $this->redirect($back);
        }
        $result = $this->mistakes->answer($user, $key, (int) $choice);
        if (null === $result) {
            $this->addFlash('error', 'Bu soru artık listende değil.');
        } elseif ($result['correct']) {
            $this->addFlash('success', 'Doğru! Bu soruyu öğrendin, listenden çıkardık.');
        } else {
            $when = null === $result['next_review'] ? '' : ' Bu soru '.UtcInstant::forPresentation($result['next_review'], 'Europe/Istanbul')->format('d.m.Y').' tarihinde yeniden tekrar listene gelecek.';
            $this->addFlash('error', 'Olmadı. Doğru cevap: '.$result['correct_answer'].'.'.$when);
        }

        return $this->redirect($back);
    }

    #[Route('/veli/cocuk/{reference}/eksik-konular', name: 'app_parent_child_gaps', methods: ['GET'], requirements: ['reference' => '[a-f0-9]{20}'])]
    #[IsGranted('ROLE_PARENT')]
    public function parent(string $reference): Response
    {
        $parent = $this->getUser();
        if (!$parent instanceof User) {
            throw $this->createAccessDeniedException();
        }
        $student = $this->parents->studentForParent($parent, $reference);
        if (!$student instanceof User) {
            throw $this->createNotFoundException();
        }

        return $this->render('parent/child_gaps.html.twig', [
            'child_name' => trim($student->getFirstName().' '.$student->getLastName()),
            'child_reference' => $reference,
            'report' => $this->mastery->forStudent($student->getId()),
            'weak_below' => StudentMasteryQuery::WEAK_BELOW,
            'min_questions' => StudentMasteryQuery::MIN_QUESTIONS,
        ]);
    }
}
