<?php

declare(strict_types=1);

namespace App\RolePreview;

use App\Entity\AcademicYear;
use App\Entity\Classroom;
use App\Entity\Institution;
use App\Entity\InstitutionMembership;
use App\Entity\Location;
use App\Entity\StudentProfile;
use App\Entity\Subject;
use App\Entity\TeacherProfessionalProfile;
use App\Entity\User;
use App\Enum\AcademicYearStatus;
use App\Enum\ClassroomStatus;
use App\Enum\GradeLevel;
use App\Enum\InstitutionMembershipRole;
use App\Enum\InstitutionType;
use App\Enum\LocationLevel;
use App\Enum\ParentStudentLinkStatus;
use App\Enum\TeacherAssignmentRole;
use App\Enum\TeachingKind;
use App\Enum\UserStatus;
use App\Repository\AcademicYearRepository;
use App\Repository\ClassroomRepository;
use App\Repository\InstitutionMembershipRepository;
use App\Repository\InstitutionRepository;
use App\Repository\LocationRepository;
use App\Repository\ParentStudentLinkRepository;
use App\Repository\StudentProfileRepository;
use App\Repository\SubjectRepository;
use App\Repository\TeacherProfessionalProfileRepository;
use App\Repository\UserRepository;
use App\Service\AcademicYearManager;
use App\Service\ClassroomManager;
use App\Service\ClassroomStudentEnrollmentManager;
use App\Service\ClassroomTeacherAssignmentManager;
use App\Service\InstitutionCreator;
use App\Service\InstitutionMembershipManager;
use App\Service\InstitutionStatusManager;
use App\Service\ParentStudentLinkCodeManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\UuidV7;

/**
 * Creates (once) and prepares the demo accounts behind "Rol olarak gez".
 *
 * Demo accounts: account_origin=demo, an undeliverable *.invalid address, password hash "!"
 * (no password can match, so nobody can sign in as them), active and email-verified so the
 * normal "active and verified" gates behave like a real account while browsing.
 */
final class DemoAccountProvisioner
{
    public const DEFAULT_GRADE = GradeLevel::Grade5;
    public const DEMO_SCHOOL_NAME = 'Testlig Demo Okulu';
    public const DEMO_SCHOOL_SLUG = 'testlig-demo-okulu';

    public function __construct(
        private readonly UserRepository $users,
        private readonly StudentProfileRepository $profiles,
        private readonly ParentStudentLinkRepository $parentLinks,
        private readonly ParentStudentLinkCodeManager $linkCodes,
        private readonly LocationRepository $locations,
        private readonly SubjectRepository $subjects,
        private readonly TeacherProfessionalProfileRepository $teacherProfiles,
        private readonly EntityManagerInterface $entityManager,
        private readonly InstitutionRepository $institutions,
        private readonly InstitutionCreator $institutionCreator,
        private readonly InstitutionStatusManager $institutionStatus,
        private readonly AcademicYearRepository $years,
        private readonly AcademicYearManager $yearManager,
        private readonly ClassroomRepository $classrooms,
        private readonly ClassroomManager $classroomManager,
        private readonly InstitutionMembershipRepository $memberships,
        private readonly InstitutionMembershipManager $membershipManager,
        private readonly ClassroomStudentEnrollmentManager $enrollments,
        private readonly ClassroomTeacherAssignmentManager $teacherAssignments,
    ) {
    }

    public function ensure(RolePreviewRole $role, string $clientIp, ?User $actor = null): User
    {
        $user = $this->ensureAccount($role);
        if (RolePreviewRole::Institution === $role) {
            if (!$actor instanceof User) {
                throw new \LogicException('The demo school is set up by a Super Admin.');
            }
            $this->ensureDemoSchool($user, $actor, $clientIp);
        }
        if (RolePreviewRole::Student === $role) {
            $this->ensureStudentProfile($user);
        }
        // Başöğretmen ve uzman öğretmen de öğretmen ilk giriş adımına takılmasın (31.12 denetimi).
        if (\in_array($role, [RolePreviewRole::Teacher, RolePreviewRole::HeadTeacher, RolePreviewRole::ExpertTeacher], true)) {
            $this->ensureTeacherProfile($user);
        }
        if (RolePreviewRole::Parent === $role) {
            $student = $this->ensure(RolePreviewRole::Student, $clientIp);
            $this->ensureParentLink($user, $student, $clientIp);
        }

        return $user;
    }

    /**
     * "Testlig Demo Okulu": the demo institution account owns it; one active year, a 5-A class,
     * the demo teacher as teacher and the demo student enrolled. Created once, then reused.
     */
    private function ensureDemoSchool(User $owner, User $actor, string $clientIp): void
    {
        $institution = $this->institutions->findOneBySlug(self::DEMO_SCHOOL_SLUG);
        if (!$institution instanceof Institution) {
            $institution = $this->institutionCreator->create($actor, $owner, self::DEMO_SCHOOL_NAME, InstitutionType::School, 'role_preview_demo');
            $this->institutionStatus->activate($institution, $actor, 'role_preview_demo');
        }
        if (!$this->memberships->findActiveMembership($owner, $institution) instanceof InstitutionMembership) {
            // Never take over a real school that happens to use the demo name.
            throw new \LogicException('Demo school slug is used by another institution.');
        }
        $years = array_values(array_filter(
            $this->years->findOperableForInstitution($institution),
            static fn (AcademicYear $y): bool => AcademicYearStatus::Active === $y->getStatus(),
        ));
        $year = $years[0] ?? null;
        if (!$year instanceof AcademicYear) {
            $now = new \DateTimeImmutable();
            $startYear = (int) $now->format('n') >= 9 ? (int) $now->format('Y') : (int) $now->format('Y') - 1;
            $year = $this->yearManager->createPlanned($institution, $owner, $startYear.'-'.($startYear + 1), new \DateTimeImmutable($startYear.'-09-01'), new \DateTimeImmutable(($startYear + 1).'-06-30'), 'role_preview_demo');
            $this->yearManager->activate($year, $owner, 'role_preview_demo');
        }
        $classroom = null;
        foreach ($this->classrooms->findByInstitution($institution) as $candidate) {
            if ('5-A' === $candidate->getName() && ClassroomStatus::Active === $candidate->getStatus()) {
                $classroom = $candidate;
            }
        }
        if (!$classroom instanceof Classroom) {
            $classroom = $this->classroomManager->create($year, $owner, '5-A', GradeLevel::Grade5, 'role_preview_demo', 'A', 30);
        }
        $teacher = $this->ensure(RolePreviewRole::Teacher, $clientIp);
        if (!$this->memberships->findMembership($teacher, $institution) instanceof InstitutionMembership) {
            $teacherMembership = $this->membershipManager->addMember($institution, $owner, $teacher, InstitutionMembershipRole::Teacher, 'role_preview_demo');
            $this->teacherAssignments->assign($classroom, $owner, $teacherMembership, TeacherAssignmentRole::HomeroomTeacher, 'role_preview_demo');
        }
        $student = $this->ensure(RolePreviewRole::Student, $clientIp);
        $studentMembership = $this->memberships->findMembership($student, $institution);
        if (!$studentMembership instanceof InstitutionMembership) {
            $studentMembership = $this->membershipManager->addMember($institution, $owner, $student, InstitutionMembershipRole::Student, 'role_preview_demo');
            $this->enrollments->enroll($classroom, $owner, $studentMembership, 'role_preview_demo');
        }
    }

    public function setStudentGrade(GradeLevel $grade): void
    {
        $student = $this->ensureAccount(RolePreviewRole::Student);
        $profile = $this->ensureStudentProfile($student);
        $profile->applyProfileDetails($grade, $profile->getSchoolName(), $profile->getCity(), $profile->getLearningGoal(), new \DateTimeImmutable(), true);
        $this->profiles->save($profile);
    }

    public function studentGrade(): ?GradeLevel
    {
        $student = $this->users->findOneByNormalizedEmail(RolePreviewRole::Student->email());

        return null === $student ? null : $this->profiles->findOneBy(['user' => $student])?->getGradeLevel();
    }

    private function ensureAccount(RolePreviewRole $role): User
    {
        $existing = $this->users->findOneByNormalizedEmail($role->email());
        if ($existing instanceof User) {
            if (!$existing->isDemo()) {
                // Never take over an account that was not created here.
                throw new \LogicException('Role preview address is used by a non-demo account.');
            }

            return $existing;
        }

        $user = User::create(
            email: $role->email(),
            normalizedEmail: $role->email(),
            firstName: $role->firstName(),
            lastName: $role->lastName(),
            passwordHash: '!',
            initialRole: $role->userRole(),
            id: new UuidV7(),
        );
        $user->markDemo();
        $user->markEmailVerified();
        $user->transitionTo(UserStatus::Active);
        $this->users->save($user);

        return $user;
    }

    private function ensureStudentProfile(User $student): StudentProfile
    {
        $profile = $this->profiles->findOneBy(['user' => $student]);
        if ($profile instanceof StudentProfile) {
            if (!$profile->getSchoolLocation() instanceof Location && ($school = $this->school()) instanceof Location) {
                $profile->linkSchoolLocation($school, new \DateTimeImmutable());
                $this->profiles->save($profile);
            }

            return $profile;
        }
        $now = new \DateTimeImmutable();
        $profile = StudentProfile::createForStudent($student, self::DEFAULT_GRADE, $now);
        $profile->applyProfileDetails(self::DEFAULT_GRADE, 'Testlig Demo Okulu', null, null, $now, true);
        // Any active school, so the first-login school question does not stop the preview.
        // Demo accounts are excluded from reports, so this adds nothing to that school's figures.
        $school = $this->school();
        if ($school instanceof Location) {
            $profile->linkSchoolLocation($school, $now);
        }
        $this->profiles->save($profile);

        return $profile;
    }

    /** Finished professional profile, so the first-login teacher form does not stop the preview. */
    private function ensureTeacherProfile(User $teacher): void
    {
        if ($this->teacherProfiles->findOneBy(['user' => $teacher]) instanceof TeacherProfessionalProfile) {
            return;
        }
        $subject = $this->subjects->findOneBy(['name' => 'Matematik']) ?? $this->subjects->findOneBy([], ['name' => 'ASC']);
        if (!$subject instanceof Subject) {
            return;
        }
        $now = new \DateTimeImmutable();
        $profile = TeacherProfessionalProfile::create($teacher, $subject, [GradeLevel::Grade5, GradeLevel::Grade6, GradeLevel::Grade7, GradeLevel::Grade8], $now, $this->school());
        $profile->applyTeachingDetails(TeachingKind::Brans, [], $now);
        $this->entityManager->persist($profile);
        $this->entityManager->flush();
    }

    private function school(): ?Location
    {
        $school = $this->locations->findOneBy(['level' => LocationLevel::School, 'active' => true], ['name' => 'ASC']);

        return $school instanceof Location ? $school : null;
    }

    private function ensureParentLink(User $parent, User $student, string $clientIp): void
    {
        foreach ($this->parentLinks->findBy(['parent' => $parent, 'student' => $student]) as $link) {
            if (ParentStudentLinkStatus::Verified === $link->getStatus()) {
                return;
            }
        }
        $issued = $this->linkCodes->issue($student);
        $this->linkCodes->redeem($parent, $issued->displayCode, $clientIp, true);
    }
}
