<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Location;
use App\Entity\StudentProfile;
use App\Entity\Subject;
use App\Entity\TeacherProfessionalProfile;
use App\Entity\TeacherProfessionalProfileSubject;
use App\Entity\User;
use App\Enum\GradeLevel;
use App\Enum\LocationLevel;
use App\Enum\SchoolStage;
use App\Enum\SchoolType;
use App\Enum\SubjectStatus;
use App\Enum\TeachingKind;
use App\Enum\UserRole;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A few provinces, districts and schools for school list tests.
 * The real MEB school list is loaded later through the admin upload.
 *
 * Older fixtures finish student and teacher setup by linking this school.
 * Görev 78 first-login tests leave their own users without a school.
 */
final class SchoolListFixtures
{
    public const SCHOOL_NAME = 'G78 Kadıköy Atatürk Ortaokulu';

    private const FIXTURE_SUBJECT_CODE = 'g78_fixture_brans';

    /**
     * @return array<string, Location> keyed by school or place name
     */
    public static function seed(EntityManagerInterface $em): array
    {
        $now = new \DateTimeImmutable();
        $created = [];

        $data = [
            'G78 İstanbul' => [
                'G78 Kadıköy' => [
                    ['G78 Kadıköy Atatürk Ortaokulu', SchoolType::Devlet, [SchoolStage::Ortaokul], 'G78-751234'],
                    ['G78 Bilgi Koleji Kadıköy Kampüsü', SchoolType::Ozel, [SchoolStage::Ilkokul, SchoolStage::Ortaokul], 'G78-982211'],
                    ['G78 Moda Anadolu Lisesi', SchoolType::Devlet, [SchoolStage::Lise], 'G78-752044'],
                ],
                'G78 Üsküdar' => [
                    ['G78 Doğa Koleji Göztepe', SchoolType::Ozel, [SchoolStage::Ilkokul, SchoolStage::Ortaokul, SchoolStage::Lise], 'G78-990017'],
                ],
            ],
            'G78 Ankara' => [
                'G78 Çankaya' => [
                    ['G78 Fenerbahçe İlkokulu', SchoolType::Devlet, [SchoolStage::Ilkokul], 'G78-751908'],
                ],
            ],
        ];

        foreach ($data as $provinceName => $districts) {
            $province = Location::create(LocationLevel::Province, $provinceName, null, $now);
            $em->persist($province);
            $created[$provinceName] = $province;
            foreach ($districts as $districtName => $schools) {
                $district = Location::create(LocationLevel::District, $districtName, $province, $now);
                $em->persist($district);
                $created[$districtName] = $district;
                foreach ($schools as [$name, $type, $stages, $code]) {
                    $school = Location::create(LocationLevel::School, $name, $district, $now);
                    $school->updateSchoolDetails($type, $code, $stages, $now);
                    $em->persist($school);
                    $created[$name] = $school;
                }
            }
        }
        $em->flush();

        return $created;
    }

    public static function school(EntityManagerInterface $em): Location
    {
        $school = $em->getRepository(Location::class)->findOneBy([
            'name' => self::SCHOOL_NAME,
            'level' => LocationLevel::School,
        ]);
        if ($school instanceof Location) {
            return $school;
        }

        $created = self::seed($em);
        $school = $created[self::SCHOOL_NAME] ?? null;
        if (!$school instanceof Location) {
            throw new \RuntimeException('Fixture school was not created.');
        }

        return $school;
    }

    /**
     * @return array{province: string, district: string, school: string}
     */
    public static function schoolChainIds(EntityManagerInterface $em): array
    {
        $school = self::school($em);
        $district = $school->getParent();
        $province = $district?->getParent();
        if (!$district instanceof Location || !$province instanceof Location) {
            throw new \RuntimeException('Fixture school chain is incomplete.');
        }

        return [
            'province' => $province->getId()->toRfc4122(),
            'district' => $district->getId()->toRfc4122(),
            'school' => $school->getId()->toRfc4122(),
        ];
    }

    public static function assignStudentSchool(EntityManagerInterface $em, User $user): void
    {
        $fresh = $em->find(User::class, $user->getId());
        if (!$fresh instanceof User) {
            return;
        }
        $profile = $em->getRepository(StudentProfile::class)->findOneBy(['user' => $fresh]);
        if (!$profile instanceof StudentProfile || !$profile->isOnboardingCompleted()) {
            return;
        }
        if ($profile->getSchoolLocation() instanceof Location) {
            return;
        }

        $profile->linkSchoolLocation(self::school($em), new \DateTimeImmutable());
        $em->flush();
    }

    public static function completeTeacher(EntityManagerInterface $em, User $user): void
    {
        $fresh = $em->find(User::class, $user->getId());
        if (!$fresh instanceof User || !self::isTeacher($fresh)) {
            return;
        }

        $now = new \DateTimeImmutable();
        $school = self::school($em);
        $profile = $em->getRepository(TeacherProfessionalProfile::class)->findOneBy(['user' => $fresh]);
        if (!$profile instanceof TeacherProfessionalProfile) {
            $profile = TeacherProfessionalProfile::create($fresh, self::subject($em), [GradeLevel::Grade5], $now, $school);
            $em->persist($profile);
            $em->flush();
        } else {
            if (!$profile->getSchoolLocation() instanceof Location) {
                $profile->linkSchoolLocation($school, $now);
            }
        }
        if (null === $profile->getTeachingKind()) {
            $profile->applyTeachingDetails(TeachingKind::Brans, $profile->getExamTargets(), $now);
        }

        $linked = $em->getRepository(TeacherProfessionalProfileSubject::class)->findOneBy([
            'profile' => $profile,
            'subject' => $profile->getSubject(),
        ]);
        if (!$linked instanceof TeacherProfessionalProfileSubject) {
            $em->persist(new TeacherProfessionalProfileSubject($profile, $profile->getSubject()));
        }
        $em->flush();
    }

    public static function removeFixtureSchools(EntityManagerInterface $em): void
    {
        $connection = $em->getConnection();
        $connection->executeStatement("DELETE FROM locations WHERE level = 'school' AND name LIKE 'G78 %' AND id NOT IN (SELECT school_location_id FROM student_profiles WHERE school_location_id IS NOT NULL) AND id NOT IN (SELECT school_location_id FROM teacher_professional_profiles WHERE school_location_id IS NOT NULL)");
        $connection->executeStatement("DELETE d FROM locations d WHERE d.level = 'district' AND d.name LIKE 'G78 %' AND NOT EXISTS (SELECT 1 FROM (SELECT parent_id FROM locations) c WHERE c.parent_id = d.id)");
        $connection->executeStatement("DELETE FROM locations WHERE level = 'province' AND name LIKE 'G78 %' AND NOT EXISTS (SELECT 1 FROM (SELECT parent_id FROM locations) c WHERE c.parent_id = locations.id)");
    }

    private static function subject(EntityManagerInterface $em): Subject
    {
        $existing = $em->getRepository(Subject::class)->findOneBy(['status' => SubjectStatus::Active], ['name' => 'ASC']);
        if ($existing instanceof Subject) {
            return $existing;
        }

        $fixture = $em->getRepository(Subject::class)->findOneBy(['code' => self::FIXTURE_SUBJECT_CODE]);
        if ($fixture instanceof Subject) {
            return $fixture;
        }

        $subject = Subject::create(
            self::FIXTURE_SUBJECT_CODE,
            'G78 Fixture Branş',
            'g78 fixture branş',
            self::FIXTURE_SUBJECT_CODE,
            new \DateTimeImmutable(),
        );
        $em->persist($subject);
        $em->flush();

        return $subject;
    }

    private static function isTeacher(User $user): bool
    {
        $roles = $user->getRoles();

        return \in_array(UserRole::Teacher->value, $roles, true)
            || \in_array(UserRole::ExpertTeacher->value, $roles, true)
            || \in_array(UserRole::HeadTeacher->value, $roles, true);
    }
}
