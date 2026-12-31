<?php

declare(strict_types=1);

namespace App\RolePreview;

use App\Entity\Location;
use App\Entity\StudentProfile;
use App\Entity\Subject;
use App\Entity\TeacherProfessionalProfile;
use App\Entity\User;
use App\Enum\GradeLevel;
use App\Enum\LocationLevel;
use App\Enum\ParentStudentLinkStatus;
use App\Enum\TeachingKind;
use App\Enum\UserStatus;
use App\Repository\LocationRepository;
use App\Repository\ParentStudentLinkRepository;
use App\Repository\StudentProfileRepository;
use App\Repository\SubjectRepository;
use App\Repository\TeacherProfessionalProfileRepository;
use App\Repository\UserRepository;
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

    public function __construct(
        private readonly UserRepository $users,
        private readonly StudentProfileRepository $profiles,
        private readonly ParentStudentLinkRepository $parentLinks,
        private readonly ParentStudentLinkCodeManager $linkCodes,
        private readonly LocationRepository $locations,
        private readonly SubjectRepository $subjects,
        private readonly TeacherProfessionalProfileRepository $teacherProfiles,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function ensure(RolePreviewRole $role, string $clientIp): User
    {
        $user = $this->ensureAccount($role);
        if (RolePreviewRole::Student === $role) {
            $this->ensureStudentProfile($user);
        }
        if (RolePreviewRole::Teacher === $role) {
            $this->ensureTeacherProfile($user);
        }
        if (RolePreviewRole::Parent === $role) {
            $student = $this->ensure(RolePreviewRole::Student, $clientIp);
            $this->ensureParentLink($user, $student, $clientIp);
        }

        return $user;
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
