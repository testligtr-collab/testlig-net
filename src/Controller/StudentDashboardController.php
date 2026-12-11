<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\HomeworkStudentListRow;
use App\Entity\User;
use App\Service\Homework\HomeworkStudentQuery;
use App\Service\InstitutionWorkspaceQuery;
use App\Service\StudentAssessmentPractice;
use App\Service\StudentProfileManager;
use App\Service\StudentTestHistoryQuery;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/ogrenci')]
#[IsGranted('ROLE_STUDENT')]
final class StudentDashboardController extends AbstractController
{
    private const HOMEWORK_LIMIT = 5;

    public function __construct(
        private readonly StudentProfileManager $profiles,
        private readonly InstitutionWorkspaceQuery $institutions,
        private readonly StudentAssessmentPractice $practice,
        private readonly HomeworkStudentQuery $homework,
        private readonly StudentTestHistoryQuery $history,
    ) {
    }

    #[Route('', name: 'app_student_dashboard', methods: ['GET'])]
    public function __invoke(): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $profile = $this->profiles->findForUser($user);
        if (null === $profile || !$profile->isOnboardingCompleted()) {
            return $this->redirectToRoute('app_student_onboarding');
        }

        $pendingHomework = array_values(array_filter(
            $this->homework->listFor($user),
            static fn (HomeworkStudentListRow $row): bool => !$row->outsideCurrentScope
                && !$row->duePassed
                && \in_array($row->statusKey, ['none', 'draft'], true),
        ));

        return $this->render('student/dashboard.html.twig', [
            'user' => $user,
            'profile' => $profile,
            'continue_test' => $this->practice->continueCard($user, $profile->getGradeLevel()),
            'pending_homework' => \array_slice($pendingHomework, 0, self::HOMEWORK_LIMIT),
            'pending_homework_total' => \count($pendingHomework),
            'last_result' => $this->history->latestCompletedFor($user),
            'quickLinks' => [
                [
                    'label' => 'Dersler',
                    'href' => $this->generateUrl('app_student_courses'),
                    'soon' => false,
                ],
                [
                    'label' => 'Testler',
                    'href' => $this->generateUrl('app_student_tests'),
                    'soon' => false,
                ],
                [
                    'label' => 'Soru-Cevap',
                    'href' => $this->generateUrl('app_student_qna_index'),
                    'soon' => false,
                ],
                [
                    'label' => 'Test geçmişim',
                    'href' => $this->generateUrl('app_student_test_history'),
                    'soon' => false,
                ],
                [
                    'label' => 'Öğrenme araçları',
                    'href' => null,
                    'soon' => true,
                ],
            ],
            'institution_memberships' => $this->institutions->accountMemberships($user),
        ]);
    }
}
