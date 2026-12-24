<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Report\StudentMasteryQuery;
use App\Report\StudentMistakeNotebook;
use App\Service\ParentLinkQuery;
use App\Service\StudentProfileManager;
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

        return $this->render('student/mistakes.html.twig', [
            'notebook' => $this->mistakes->forStudent($user, '' === $subject ? null : $subject),
            'subject' => $subject,
            'attempt_limit' => StudentMistakeNotebook::ATTEMPT_LIMIT,
        ]);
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
