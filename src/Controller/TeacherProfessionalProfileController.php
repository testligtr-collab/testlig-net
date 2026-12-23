<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\TeacherProfessionalProfileRequest;
use App\Entity\Subject;
use App\Entity\TeacherProfessionalProfile;
use App\Entity\User;
use App\Enum\ExamTarget;
use App\Enum\GradeLevel;
use App\Enum\LocationLevel;
use App\Enum\TeachingKind;
use App\Exception\TeacherProfessionalProfileException;
use App\FeatureFlag\FeatureFlag;
use App\FeatureFlag\FeatureFlags;
use App\Form\TeacherProfessionalProfileFormType;
use App\Repository\LocationRepository;
use App\Repository\SubjectRepository;
use App\School\SchoolChoice;
use App\School\SchoolSearch;
use App\Service\ActiveVerifiedUserPolicy;
use App\Service\TeacherProfessionalProfileManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

#[Route('/ogretmen')]
#[IsGranted('ROLE_TEACHER')]
final class TeacherProfessionalProfileController extends AbstractController
{
    private const CSRF_ID = 'teacher_professional_profile';

    public function __construct(
        private readonly TeacherProfessionalProfileManager $profiles,
        private readonly SubjectRepository $subjects,
        private readonly LocationRepository $locations,
        private readonly ActiveVerifiedUserPolicy $activeVerifiedUsers,
        private readonly SchoolChoice $schoolChoice,
        private readonly SchoolSearch $schoolSearch,
        private readonly FeatureFlags $featureFlags,
    ) {
    }

    #[Route('/profil', name: 'app_teacher_profile', methods: ['GET', 'POST'])]
    public function __invoke(Request $request): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User || !$this->activeVerifiedUsers->isActiveAndVerified($user)) {
            throw $this->createAccessDeniedException('Bu işlem için yetkiniz yok.');
        }

        $activeSubjects = $this->subjects->findActiveOrdered();
        $profile = $this->profiles->findForUser($user);
        $firstLogin = $this->profiles->needsFirstLogin($user);
        $errors = [];
        $input = [];
        $status = Response::HTTP_OK;

        if ($request->isMethod('POST') && $request->request->has('teacher_profile')) {
            return $this->saveLegacyForm($request, $user, $activeSubjects, $profile);
        }

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid(self::CSRF_ID, $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException('Geçersiz güvenlik anahtarı.');
            }
            if ([] === $activeSubjects) {
                $this->addFlash('error', TeacherProfessionalProfileException::catalogClosed()->getMessage());

                return $this->redirectToRoute('app_teacher_profile');
            }
            $input = $request->request->all();
            try {
                $this->profiles->saveFirstLogin($user, $input);
                $this->addFlash('success', 'Mesleki profil kaydedildi.');

                return $this->redirectToRoute($firstLogin ? 'app_workspace_dashboard' : 'app_teacher_profile');
            } catch (TeacherProfessionalProfileException $exception) {
                if ($exception->getMessage() === TeacherProfessionalProfileException::unauthorized()->getMessage()) {
                    throw $this->createAccessDeniedException($exception->getMessage());
                }
                $errors[] = $exception->getMessage();
                $status = Response::HTTP_UNPROCESSABLE_ENTITY;
            }
        }

        $query = $request->query->all();
        if (!$request->isMethod('POST') && isset($query['school_lookup'])) {
            $input = $query;
        }

        $school = $profile?->getSchoolLocation();
        $suggestion = null === $school ? $this->schoolChoice->latestSuggestion($user) : null;
        $provinceId = \is_string($input['province'] ?? null) ? $input['province'] : ($school?->getParent()?->getParent()?->getId()->toRfc4122() ?? $suggestion?->getProvince()->getId()->toRfc4122() ?? '');
        $districtId = \is_string($input['district'] ?? null) ? $input['district'] : ($school?->getParent()?->getId()->toRfc4122() ?? $suggestion?->getDistrict()->getId()->toRfc4122() ?? '');

        $provinces = [];
        foreach ($this->locations->findActiveChildren(null) as $province) {
            $provinces[] = ['id' => $province->getId()->toRfc4122(), 'name' => $province->getName()];
        }
        $districts = [];
        if (Uuid::isValid($provinceId)) {
            foreach ($this->locations->findActiveChildren(Uuid::fromString($provinceId)) as $district) {
                if (LocationLevel::District === $district->getLevel()) {
                    $districts[] = ['id' => $district->getId()->toRfc4122(), 'name' => $district->getName()];
                }
            }
        }
        $results = ['schools' => [], 'hasMore' => false];
        if (isset($query['school_lookup'])) {
            $results = $this->schoolSearch->search(
                $districtId ?: null,
                $provinceId ?: null,
                \is_string($input['type'] ?? null) ? $input['type'] : null,
                \is_string($input['school_query'] ?? null) ? $input['school_query'] : '',
                1,
            );
        }

        $selectedSubjects = [];
        if (\is_array($input['subjects'] ?? null)) {
            $selectedSubjects = array_values(array_filter($input['subjects'], 'is_string'));
        } else {
            foreach ($this->profiles->selectedSubjects($profile) as $subject) {
                $selectedSubjects[] = $subject->getId()->toRfc4122();
            }
        }
        $selectedGrades = [];
        if (\is_array($input['grade_levels'] ?? null)) {
            $selectedGrades = array_map(static fn (mixed $v): string => \is_scalar($v) ? (string) $v : '', $input['grade_levels']);
        } elseif ($profile instanceof TeacherProfessionalProfile) {
            foreach ($profile->getGradeLevels() as $grade) {
                $selectedGrades[] = (string) $grade->value;
            }
        }
        $selectedTargets = [];
        if (\is_array($input['exam_targets'] ?? null)) {
            $selectedTargets = array_values(array_filter($input['exam_targets'], 'is_string'));
        } elseif ($profile instanceof TeacherProfessionalProfile) {
            foreach ($profile->getExamTargets() as $target) {
                $selectedTargets[] = $target->value;
            }
        }

        $savedKind = $profile?->getTeachingKind();
        $kind = \is_string($input['teaching_kind'] ?? null)
            ? $input['teaching_kind']
            : ($savedKind instanceof TeachingKind ? $savedKind->value : TeachingKind::Brans->value);

        $response = $this->render('teacher/profile.html.twig', [
            'user' => $user,
            'profile' => $profile,
            'first_login' => $firstLogin,
            'errors' => $errors,
            'catalog_open' => [] !== $activeSubjects,
            'school_catalog_open' => $this->profiles->hasActiveSchoolChain(),
            'subjects' => $activeSubjects,
            'selected_subjects' => $selectedSubjects,
            'selected_grades' => $selectedGrades,
            'selected_targets' => $selectedTargets,
            'teaching_kind' => $kind,
            'kinds' => TeachingKind::cases(),
            'exam_targets' => ExamTarget::cases(),
            'class_grades' => array_filter(GradeLevel::cases(), static fn (GradeLevel $g): bool => $g->value <= 4),
            'branch_grades' => array_values(array_filter(GradeLevel::cases(), static fn (GradeLevel $g): bool => $g->value >= 5)),
            'high_school_open' => $this->featureFlags->isEnabled(FeatureFlag::HighSchool),
            'provinces' => $provinces,
            'districts' => $districts,
            'province_id' => $provinceId,
            'district_id' => $districtId,
            'school_id' => \is_string($input['school'] ?? null) ? $input['school'] : ($school?->getId()->toRfc4122() ?? ''),
            'school_name' => $school?->getName() ?? '',
            'school_type' => \is_string($input['type'] ?? null) ? $input['type'] : '',
            'suggestion' => $suggestion,
            'input' => $input,
            'csrf_id' => self::CSRF_ID,
            'school_label' => $this->schoolLabel($profile),
        ], new Response(status: $status));
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /**
     * Keeps the earlier teacher_profile form submission working: one subject, grades and the
     * optional province, district and school chain, with the same validation and CSRF token.
     *
     * @param list<Subject> $activeSubjects
     */
    private function saveLegacyForm(Request $request, User $user, array $activeSubjects, ?TeacherProfessionalProfile $profile): Response
    {
        if ([] === $activeSubjects) {
            $this->addFlash('error', TeacherProfessionalProfileException::catalogClosed()->getMessage());

            return $this->redirectToRoute('app_teacher_profile');
        }

        $dto = $profile instanceof TeacherProfessionalProfile
            ? TeacherProfessionalProfileRequest::fromProfile($profile, $activeSubjects)
            : new TeacherProfessionalProfileRequest();
        $form = $this->createForm(TeacherProfessionalProfileFormType::class, $dto, [
            'subjects' => $activeSubjects,
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $saved = $this->profiles->save($user, $dto);
                if (null === $saved->getTeachingKind()) {
                    $grades = array_map(static fn (GradeLevel $grade): int => $grade->value, $saved->getGradeLevels());
                    $kind = [] !== $grades && max($grades) <= 4 ? TeachingKind::Sinif : TeachingKind::Brans;
                    $this->profiles->markTeachingKind($saved, $kind);
                }
                $this->addFlash('success', 'Mesleki profil kaydedildi.');
            } catch (TeacherProfessionalProfileException $exception) {
                if ($exception->getMessage() === TeacherProfessionalProfileException::unauthorized()->getMessage()) {
                    throw $this->createAccessDeniedException($exception->getMessage());
                }
                $this->addFlash('error', $exception->getMessage());
            }
        } elseif ($form->isSubmitted()) {
            foreach ($form->getErrors(true) as $error) {
                $this->addFlash('error', $error->getMessage());
            }
        }

        return $this->redirectToRoute('app_teacher_profile');
    }

    #[Route('/profil/konumlar', name: 'app_teacher_profile_locations', methods: ['GET'])]
    public function locations(Request $request): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User || !$this->activeVerifiedUsers->isActiveAndVerified($user)) {
            throw $this->createAccessDeniedException('Bu işlem için yetkiniz yok.');
        }

        $parent = $request->query->getString('parent');
        $parentId = null;
        if ('' !== $parent) {
            if (!Uuid::isValid($parent)) {
                throw $this->createNotFoundException();
            }
            $parentId = Uuid::fromString($parent);
        }
        $rows = [];
        foreach ($this->locations->findActiveChildren($parentId) as $location) {
            $rows[] = [
                'id' => $location->getId()->toRfc4122(),
                'name' => $location->getName(),
            ];
        }
        $response = $this->json(['locations' => $rows]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    private function schoolLabel(?TeacherProfessionalProfile $profile): ?string
    {
        $school = $profile?->getSchoolLocation();
        $district = $school?->getParent();
        $province = $district?->getParent();
        if (null === $school || null === $district || null === $province) {
            return null;
        }

        return $province->getName().' / '.$district->getName().' / '.$school->getName();
    }
}
