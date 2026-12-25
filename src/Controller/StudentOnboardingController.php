<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Enum\GradeLevel;
use App\Exception\StudentProfileException;
use App\FeatureFlag\FeatureFlag;
use App\FeatureFlag\FeatureFlags;
use App\Repository\LocationRepository;
use App\School\SchoolChoice;
use App\Service\StudentProfileManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/ogrenci')]
#[IsGranted('ROLE_STUDENT')]
final class StudentOnboardingController extends AbstractController
{
    private const CSRF_ID = 'student_school_onboarding';

    public function __construct(
        private readonly StudentProfileManager $profiles,
        private readonly LocationRepository $locations,
        private readonly FeatureFlags $featureFlags,
        private readonly SchoolChoice $schoolChoice,
        private readonly \App\School\SchoolSearch $schoolSearch,
        private readonly \App\Trial\TrialMembership $trial,
        private readonly \Psr\Log\LoggerInterface $logger,
    ) {
    }

    #[Route('/kurulum', name: 'app_student_onboarding', methods: ['GET', 'POST'])]
    public function __invoke(Request $request): Response
    {
        $user = $this->requireStudentUser();
        $existing = $this->profiles->findForUser($user);
        $errors = [];
        $input = [];
        $status = Response::HTTP_OK;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid(self::CSRF_ID, $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException('Geçersiz güvenlik anahtarı.');
            }
            $input = $request->request->all();
            $gradeValue = $input['grade'] ?? null;
            $grade = \is_string($gradeValue) && ctype_digit($gradeValue) ? GradeLevel::tryFrom((int) $gradeValue) : null;
            try {
                $this->profiles->completeSchoolOnboarding($user, $grade, $input);
                $this->addFlash('success', 'Profilin hazır. Öğrenmeye devam edebilirsin.');
                try {
                    $license = $this->trial->grantIfEligible($user);
                    if (null !== $license) {
                        $this->addFlash('success', 'Hoş geldin! '.$license->getPackage()->getName().' paketini '.$license->getValidUntil()->setTimezone(new \DateTimeZone('Europe/Istanbul'))->format('d.m.Y').' tarihine kadar ücretsiz deneyebilirsin.');
                    }
                } catch (\Throwable $exception) {
                    $this->logger->error('Trial membership grant failed.', ['exception' => $exception]);
                }

                return $this->redirectToRoute('app_student_dashboard');
            } catch (StudentProfileException $exception) {
                $errors[] = $exception->getMessage();
                $status = Response::HTTP_UNPROCESSABLE_ENTITY;
            }
        }

        $highSchoolOpen = $this->featureFlags->isEnabled(FeatureFlag::HighSchool);
        $currentGrade = $existing?->getGradeLevel();
        $grades = [];
        foreach (GradeLevel::cases() as $grade) {
            $grades[] = [
                'value' => $grade->value,
                'label' => $grade->value.'. sınıf',
                'selectable' => $this->profiles->isGradeSelectable($grade, $currentGrade),
            ];
        }

        $selectedGrade = $input['grade'] ?? $currentGrade?->value;
        $school = $existing?->getSchoolLocation();
        $suggestion = null === $school ? $this->schoolChoice->latestSuggestion($user) : null;

        $provinces = [];
        foreach ($this->locations->findActiveChildren(null) as $province) {
            $provinces[] = ['id' => $province->getId()->toRfc4122(), 'name' => $province->getName()];
        }

        $query = $request->query->all();
        if (!$request->isMethod('POST') && isset($query['school_lookup'])) {
            $input = $query;
        }
        $provinceId = \is_string($input['province'] ?? null) ? $input['province'] : ($school?->getParent()?->getParent()?->getId()->toRfc4122() ?? $suggestion?->getProvince()->getId()->toRfc4122() ?? '');
        $districtId = \is_string($input['district'] ?? null) ? $input['district'] : ($school?->getParent()?->getId()->toRfc4122() ?? $suggestion?->getDistrict()->getId()->toRfc4122() ?? '');
        $districts = [];
        if (\Symfony\Component\Uid\Uuid::isValid($provinceId)) {
            foreach ($this->locations->findActiveChildren(\Symfony\Component\Uid\Uuid::fromString($provinceId)) as $district) {
                if (\App\Enum\LocationLevel::District === $district->getLevel()) {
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
        if (!$request->isMethod('POST') && \is_string($query['grade'] ?? null)) {
            $selectedGrade = $query['grade'];
        }

        return $this->render('student/onboarding.html.twig', [
            'user' => $user,
            'errors' => $errors,
            'grades' => $grades,
            'selected_grade' => \is_scalar($selectedGrade) ? (string) $selectedGrade : '',
            'high_school_open' => $highSchoolOpen,
            'provinces' => $provinces,
            'province_id' => $provinceId,
            'district_id' => $districtId,
            'districts' => $districts,
            'results' => $results,
            'school_id' => \is_string($input['school'] ?? null) ? $input['school'] : ($school?->getId()->toRfc4122() ?? ''),
            'school_name' => $school?->getName() ?? '',
            'school_type' => \is_string($input['type'] ?? null) ? $input['type'] : '',
            'suggestion' => $suggestion,
            'old_school_name' => null === $school ? $existing?->getSchoolName() : null,
            'school_catalog_open' => $this->schoolChoice->catalogOpen(),
            'input' => $input,
            'csrf_id' => self::CSRF_ID,
        ], new Response(status: $status));
    }

    private function requireStudentUser(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }
}
