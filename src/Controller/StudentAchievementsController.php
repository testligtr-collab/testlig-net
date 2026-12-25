<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Gamification\StudentAchievements;
use App\Service\StudentProfileManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * X03 oyunlaştırma: the student's own points, level, streak and badges.
 */
final class StudentAchievementsController extends AbstractController
{
    public function __construct(
        private readonly StudentAchievements $achievements,
        private readonly StudentProfileManager $profiles,
    ) {
    }

    #[Route('/ogrenci/rozetlerim', name: 'app_student_achievements', methods: ['GET'])]
    #[IsGranted('ROLE_STUDENT')]
    public function index(): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }
        if (!$this->profiles->isOnboardingCompleted($user)) {
            return $this->redirectToRoute('app_student_onboarding');
        }

        $response = $this->render('student/achievements.html.twig', [
            'achievements' => $this->achievements->forStudent($user),
            'points' => [
                'test' => StudentAchievements::POINTS_PER_TEST,
                'correct' => StudentAchievements::POINTS_PER_CORRECT,
                'topic' => StudentAchievements::POINTS_PER_TOPIC,
                'mistake' => StudentAchievements::POINTS_PER_MISTAKE,
            ],
            'quest_bonus_each' => \App\Gamification\WeeklyQuests::BONUS_POINTS,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
