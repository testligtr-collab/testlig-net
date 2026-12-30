<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\TeacherProfessionalProfile;
use App\Entity\User;
use App\Enum\GradeLevel;
use App\Enum\LearningContentType;
use App\Enum\ParentStudentLinkStatus;
use App\FeatureFlag\FeatureFlag;
use App\FeatureFlag\RequiresFeature;
use App\Interactive\InteractiveCatalogQuery;
use App\Repository\ParentStudentLinkRepository;
use App\Repository\TeacherProfessionalProfileRepository;
use App\Service\InstitutionWorkspaceGate;
use App\Service\StudentProfileManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Games and simulations in the teacher, parent and institution panels (Hüseyin, 30.12.2026):
 * the same published platform catalog students see, to browse and try. Results are saved
 * only for students (the player's result endpoint is student-only). The catalog itself is public
 * (/oyunlar), so the teacher pages only need a signed-in account (some teachers hold just an
 * institution membership, no global teacher role).
 */
#[RequiresFeature(FeatureFlag::InteractiveCatalog)]
final class PanelInteractiveCatalogController extends AbstractController
{
    public function __construct(
        private readonly InteractiveCatalogQuery $catalog,
        private readonly TeacherProfessionalProfileRepository $teacherProfiles,
        private readonly ParentStudentLinkRepository $parentLinks,
        private readonly StudentProfileManager $studentProfiles,
        private readonly InstitutionWorkspaceGate $institutionGate,
    ) {
    }

    #[Route('/ogretmen/oyunlar', name: 'app_teacher_games', methods: ['GET'])]
    public function teacherGames(Request $request): Response
    {
        return $this->panel($request, LearningContentType::EducationalGame, 'teacher');
    }

    #[Route('/ogretmen/simulasyonlar', name: 'app_teacher_simulations', methods: ['GET'])]
    public function teacherSimulations(Request $request): Response
    {
        return $this->panel($request, LearningContentType::Simulation, 'teacher');
    }

    #[Route('/veli/oyunlar', name: 'app_parent_games', methods: ['GET'])]
    #[IsGranted('ROLE_PARENT')]
    public function parentGames(Request $request): Response
    {
        return $this->panel($request, LearningContentType::EducationalGame, 'parent');
    }

    #[Route('/veli/simulasyonlar', name: 'app_parent_simulations', methods: ['GET'])]
    #[IsGranted('ROLE_PARENT')]
    public function parentSimulations(Request $request): Response
    {
        return $this->panel($request, LearningContentType::Simulation, 'parent');
    }

    #[Route('/kurum/oyunlar', name: 'app_institution_games', methods: ['GET'])]
    public function institutionGames(Request $request): Response
    {
        return $this->panel($request, LearningContentType::EducationalGame, 'institution');
    }

    #[Route('/kurum/simulasyonlar', name: 'app_institution_simulations', methods: ['GET'])]
    public function institutionSimulations(Request $request): Response
    {
        return $this->panel($request, LearningContentType::Simulation, 'institution');
    }

    private function panel(Request $request, LearningContentType $type, string $panel): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException('Bu sayfaya erişilemiyor.');
        }
        $isSim = LearningContentType::Simulation === $type;
        $frame = [];
        if ('institution' === $panel) {
            $decision = $this->institutionGate->resolve($user);
            if (InstitutionWorkspaceGate::PANEL !== $decision->outcome || null === $decision->selected) {
                throw new AccessDeniedHttpException('Bu sayfaya erişilemiyor.');
            }
            $frame = [
                'nav' => $isSim ? 'simulations' : 'games',
                'institution_name' => $decision->selected->getInstitution()->getName(),
                'role_label' => InstitutionWorkspaceGate::roleLabel($decision->selected->getRole()->value),
                'can_switch' => \count($decision->options) > 1,
                'options' => $decision->options,
            ];
        }

        $grade = $this->gradeFromRequest($request) ?? $this->defaultGrade($user, $panel);
        $subject = $request->query->getString('ders');
        $route = 'app_'.$panel.'_'.($isSim ? 'simulations' : 'games');

        $cards = $this->catalog->list($type, $grade, '' !== $subject ? $subject : null, false);

        return $this->render('interactive/panel_catalog.html.twig', $frame + [
            'layout' => $panel.'/layout.html.twig',
            'panel' => $panel,
            'title' => $isSim ? 'Simülasyonlar' : 'Oyunlar',
            'is_sim' => $isSim,
            'cards' => $cards,
            'grades_with_content' => [] === $cards ? $this->catalog->gradesWithContent($type) : [],
            'grade' => $grade,
            'grades' => array_values(array_filter(GradeLevel::cases(), fn (GradeLevel $g): bool => $this->studentProfiles->isGradeSelectable($g))),
            'subject' => $subject,
            'subjects' => $this->catalog->subjects(),
            'filter_action' => $this->generateUrl($route),
        ]);
    }

    /** Teacher: first grade they teach; parent: their child's grade; otherwise 5. */
    private function defaultGrade(User $user, string $panel): GradeLevel
    {
        if ('teacher' === $panel) {
            $profile = $this->teacherProfiles->findOneBy(['user' => $user]);
            if ($profile instanceof TeacherProfessionalProfile && [] !== $profile->getGradeLevels()) {
                return $profile->getGradeLevels()[0];
            }
        }
        if ('parent' === $panel) {
            foreach ($this->parentLinks->findBy(['parent' => $user, 'status' => ParentStudentLinkStatus::Verified]) as $link) {
                $grade = $this->studentProfiles->findForUser($link->getStudent())?->getGradeLevel();
                if ($grade instanceof GradeLevel) {
                    return $grade;
                }
            }
        }

        return GradeLevel::Grade5;
    }

    private function gradeFromRequest(Request $request): ?GradeLevel
    {
        $raw = $request->query->get('sinif');
        if (!\is_string($raw) || 1 !== preg_match('/^\d{1,2}$/', $raw)) {
            return null;
        }

        return GradeLevel::tryFrom((int) $raw);
    }
}
