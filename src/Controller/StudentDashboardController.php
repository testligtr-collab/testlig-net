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
        private readonly \App\Learning\StudentTopicProgressTracker $topicProgress,
        private readonly \App\Gamification\StudentAchievements $achievements,
        private readonly \App\Trial\TrialMembership $trial,
        private readonly \App\Learning\StudentDailyPlan $dailyPlan,
        private readonly \App\GuestExam\GuestExamClaimer $guestExams,
        private readonly \App\Report\StudentMistakeNotebook $mistakes,
        private readonly \App\Learning\StudentWeeklyActivity $weekly,
        private readonly \App\FeatureFlag\FeatureFlags $flags,
        private readonly \App\Learning\StudentCourseProgress $courseProgress,
        private readonly \App\Service\StudentCatalogQuery $catalog,
    ) {
    }

    #[Route('', name: 'app_student_dashboard', methods: ['GET'])]
    public function __invoke(\Symfony\Component\HttpFoundation\Request $request): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $profile = $this->profiles->findForUser($user);
        if (null === $profile || !$profile->isOnboardingCompleted()) {
            return $this->redirectToRoute('app_student_onboarding');
        }

        $guestToken = $request->cookies->get(\App\GuestExam\GuestExam::COOKIE);
        $guestClaim = \is_string($guestToken) ? $this->guestExams->claim($user, $guestToken) : null;
        if (null !== $guestClaim) {
            $this->addFlash($guestClaim['type'], $guestClaim['message']);
        }

        $pendingHomework = array_values(array_filter(
            $this->homework->listFor($user),
            static fn (HomeworkStudentListRow $row): bool => !$row->outsideCurrentScope
                && !$row->duePassed
                && \in_array($row->statusKey, ['none', 'draft'], true),
        ));

        $response = $this->render('student/dashboard.html.twig', [
            'user' => $user,
            'profile' => $profile,
            'continue_test' => $this->practice->continueCard($user, $profile->getGradeLevel()),
            'continue_topic' => $this->topicProgress->latest($user),
            'achievements' => $this->achievements->forStudent($user),
            'trial' => $trialStatus = $this->trial->status($user),
            'trial_ended' => null === $trialStatus && $this->trial->hasEnded($user),
            'daily_plan' => $this->dailyPlan->forStudent($user),
            'mistakes_due' => $this->mistakes->forStudent($user, null, true)['due'],
            'pending_homework' => \array_slice($pendingHomework, 0, self::HOMEWORK_LIMIT),
            'pending_homework_total' => \count($pendingHomework),
            'last_result' => $this->history->latestCompletedFor($user),
            'week' => $this->weekly->forStudent($user),
            'course_subjects' => \array_slice($this->catalog->listPublishedSubjectsForGrade($profile->getGradeLevel()), 0, 6),
            'course_progress' => $this->courseProgress->forStudent($user, $profile->getGradeLevel())['subjects'],
            'games_enabled' => $this->flags->isEnabled(\App\FeatureFlag\FeatureFlag::InteractiveCatalog),
            'quickLinks' => [
                [
                    'label' => 'Derslerim',
                    'href' => $this->generateUrl('app_student_courses'),
                    'hint' => 'Konu anlatımları ve PDF’ler',
                    'soon' => false,
                ],
                [
                    'label' => 'Testlerim',
                    'href' => $this->generateUrl('app_student_tests'),
                    'hint' => 'Sınıfına açık testler',
                    'soon' => false,
                ],
                [
                    'label' => 'Soru-Cevap',
                    'href' => $this->generateUrl('app_student_qna_index'),
                    'hint' => 'Takıldığın yeri sor',
                    'soon' => false,
                ],
                [
                    'label' => 'Geçmişim',
                    'href' => $this->generateUrl('app_student_test_history'),
                    'hint' => 'Çözdüğün testler',
                    'soon' => false,
                ],
            ],
            'institution_memberships' => $this->institutions->accountMemberships($user),
        ]);
        if (null !== $guestClaim) {
            $response->headers->clearCookie(\App\GuestExam\GuestExam::COOKIE, '/');
        }

        return $response;
    }
}
