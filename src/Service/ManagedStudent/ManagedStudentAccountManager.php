<?php

declare(strict_types=1);

namespace App\Service\ManagedStudent;

use App\Dto\SecurityAuditContext;
use App\Entity\AcademicYear;
use App\Entity\Classroom;
use App\Entity\ClassroomStudentEnrollment;
use App\Entity\Institution;
use App\Entity\InstitutionMembership;
use App\Entity\StudentProfile;
use App\Entity\User;
use App\Enum\AcademicYearStatus;
use App\Enum\ClassroomStatus;
use App\Enum\InstitutionMembershipRole;
use App\Enum\InstitutionMembershipStatus;
use App\Enum\InstitutionStatus;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Enum\StudentEnrollmentStatus;
use App\Exception\ClassroomStudentEnrollmentException;
use App\Exception\DuplicateUsernameException;
use App\Exception\ManagedStudentException;
use App\Repository\ClassroomRepository;
use App\Repository\InstitutionMembershipRepository;
use App\Repository\UserRepository;
use App\Security\InstitutionAuthorizationCacheInvalidator;
use App\Service\ActiveVerifiedUserPolicy;
use App\Service\ClassroomStudentEnrollmentManager;
use App\Service\InstitutionalFreshEntityLoader;
use App\Service\InvitationCodeDigestHasher;
use App\Service\SecurityAuditRecorder;
use App\Service\UserFactory;
use App\Service\UsernameNormalizer;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Institution leaders create personal, username-based student accounts inside one of
 * their classrooms and reset their passwords (Görev 82).
 *
 * Plain passwords exist only in the returned credentials of one response.
 */
final class ManagedStudentAccountManager
{
    public const MAX_ROWS = 500;
    private const SCHOOL_NUMBER_MAX = 20;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserFactory $userFactory,
        private readonly UserRepository $users,
        private readonly UsernameNormalizer $usernames,
        private readonly ReadablePasswordGenerator $passwords,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly InstitutionMembershipRepository $memberships,
        private readonly ClassroomRepository $classrooms,
        private readonly ClassroomStudentEnrollmentManager $enrollments,
        private readonly InstitutionalFreshEntityLoader $freshEntities,
        private readonly ActiveVerifiedUserPolicy $activeVerifiedUserPolicy,
        private readonly InvitationCodeDigestHasher $hasher,
        private readonly SecurityAuditRecorder $auditRecorder,
        private readonly InstitutionAuthorizationCacheInvalidator $authCache,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Throws when the actor may not manage students of this institution or the classroom
     * cannot be opened. Used by the controller before rendering forms.
     */
    public function assertCanManage(User $actor, Institution $institution, string $classroomReference): Classroom
    {
        $this->assertLeader($actor, $institution);
        $classroom = $this->classroomInInstitution($institution, $classroomReference);
        if (!$classroom instanceof Classroom) {
            throw ManagedStudentException::notFound();
        }

        return $classroom;
    }

    /**
     * Creates one account per non-blank row. Valid rows succeed even when others fail.
     *
     * @param list<ManagedStudentInput> $inputs
     */
    public function create(User $actor, Institution $institution, string $classroomReference, array $inputs, bool $parentNoticeConfirmed): ManagedStudentBatchResult
    {
        if (!$parentNoticeConfirmed) {
            throw ManagedStudentException::noticeRequired();
        }
        $classroom = $this->assertCanManage($actor, $institution, $classroomReference);

        return $this->createInClassroom($actor, $institution, $classroom, $inputs);
    }

    /**
     * Same as create() for a classroom already resolved by importTargets().
     *
     * @param list<ManagedStudentInput> $inputs
     */
    public function createForImport(User $actor, Institution $institution, Classroom $classroom, array $inputs, bool $parentNoticeConfirmed): ManagedStudentBatchResult
    {
        if (!$parentNoticeConfirmed) {
            throw ManagedStudentException::noticeRequired();
        }
        $this->assertLeader($actor, $institution);
        if (!$classroom->getInstitution()->getId()->equals($institution->getId())) {
            throw ManagedStudentException::notFound();
        }

        return $this->createInClassroom($actor, $institution, $classroom, $inputs);
    }

    /**
     * Open classrooms of the institution's active academic year, keyed "grade|SECTION".
     * A key used by two classrooms maps to null (ambiguous).
     *
     * @return array<string, Classroom|null>
     */
    public function importTargets(User $actor, Institution $institution): array
    {
        $this->assertLeader($actor, $institution);
        /** @var list<Classroom> $classrooms */
        $classrooms = $this->entityManager->createQueryBuilder()
            ->select('c', 'y')
            ->from(Classroom::class, 'c')
            ->innerJoin('c.academicYear', 'y')
            ->andWhere('c.institution = :institution')
            ->andWhere('c.status = :open')
            ->andWhere('y.status = :active')
            ->setParameter('institution', $institution->getId(), 'uuid')
            ->setParameter('open', ClassroomStatus::Active)
            ->setParameter('active', AcademicYearStatus::Active)
            ->getQuery()
            ->getResult();
        $targets = [];
        foreach ($classrooms as $classroom) {
            $key = self::targetKey($classroom->getGradeLevel()->value, (string) $classroom->getSectionCode());
            $targets[$key] = \array_key_exists($key, $targets) ? null : $classroom;
        }

        return $targets;
    }

    public static function targetKey(int $grade, string $section): string
    {
        return $grade.'|'.mb_strtoupper(trim($section), 'UTF-8');
    }

    /**
     * School numbers from the list that the institution already uses.
     *
     * @param list<string> $numbers normalized numbers
     *
     * @return array<string, true>
     */
    public function takenSchoolNumbers(Institution $institution, array $numbers): array
    {
        if ([] === $numbers) {
            return [];
        }
        /** @var list<array{n: string}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('m.schoolNumber AS n')
            ->from(InstitutionMembership::class, 'm')
            ->andWhere('m.institution = :institution')
            ->andWhere('m.schoolNumber IN (:numbers)')
            ->setParameter('institution', $institution->getId(), 'uuid')
            ->setParameter('numbers', $numbers)
            ->getQuery()
            ->getArrayResult();
        $taken = [];
        foreach ($rows as $row) {
            $taken[$row['n']] = true;
        }

        return $taken;
    }

    /**
     * @param list<ManagedStudentInput> $inputs
     */
    private function createInClassroom(User $actor, Institution $institution, Classroom $classroom, array $inputs): ManagedStudentBatchResult
    {
        $rows = array_values(array_filter($inputs, static fn (ManagedStudentInput $i): bool => !$i->isBlank()));
        if ([] === $rows) {
            throw ManagedStudentException::invalid('En az bir öğrenci yaz.');
        }
        if (\count($rows) > self::MAX_ROWS) {
            throw ManagedStudentException::invalid(\sprintf('Tek seferde en çok %d öğrenci eklenebilir.', self::MAX_ROWS));
        }

        $credentials = [];
        $errors = [];
        $seenNumbers = [];
        foreach ($rows as $input) {
            $name = trim($input->firstName.' '.$input->lastName);
            $number = self::normalizeSchoolNumber($input->schoolNumber);
            try {
                if (null === $number) {
                    throw ManagedStudentException::invalid('Okul numarası yalnız harf, rakam ve tire içerebilir (en çok 20 karakter).');
                }
                if (isset($seenNumbers[$number])) {
                    throw ManagedStudentException::invalid('Aynı okul numarası listede iki kez var.');
                }
                $seenNumbers[$number] = true;
                $credentials[] = $this->createOne($actor, $institution, $classroom, $input, $number);
            } catch (ManagedStudentException $exception) {
                if (\in_array($exception->reason, [ManagedStudentException::UNAUTHORIZED, ManagedStudentException::UNAVAILABLE], true)) {
                    throw $exception;
                }
                $errors[] = new ManagedStudentRowError($input->row, $name, trim($input->schoolNumber), $exception->getMessage());
            }
        }

        return new ManagedStudentBatchResult($credentials, $errors);
    }

    public function resetPassword(User $actor, Institution $institution, string $classroomReference, string $enrollmentReference): ManagedStudentCredential
    {
        $classroom = $this->assertCanManage($actor, $institution, $classroomReference);
        $enrollment = $this->enrollmentInClassroom($classroom, $enrollmentReference);
        if (!$enrollment instanceof ClassroomStudentEnrollment) {
            throw ManagedStudentException::notFound();
        }
        $membership = $enrollment->getStudentMembership();
        $student = $membership->getUser();
        if (!$student->isInstitutionManaged()) {
            throw ManagedStudentException::notManaged();
        }

        $plain = $this->passwords->generate();
        $studentId = $student->getId();
        try {
            $this->entityManager->wrapInTransaction(function () use ($studentId, $plain, $actor, $institution, $classroom, $membership): void {
                $locked = $this->freshEntities->findFreshLockedUser($studentId, LockMode::PESSIMISTIC_WRITE);
                if (!$locked instanceof User || !$locked->isInstitutionManaged()) {
                    throw ManagedStudentException::notFound();
                }
                $locked->setPassword($this->passwordHasher->hashPassword($locked, $plain));
                $this->audit($actor, $locked, SecurityAuditAction::InstitutionManagedStudentPasswordReset, [
                    'source' => 'institution_managed_student',
                    'reason_code' => 'managed_student_password_reset',
                    'institution_id' => $institution->getId()->toRfc4122(),
                    'classroom_id' => $classroom->getId()->toRfc4122(),
                    'membership_id' => $membership->getId()->toRfc4122(),
                ]);
                $this->entityManager->flush();
            });
        } catch (DeadlockException|LockWaitTimeoutException) {
            throw ManagedStudentException::conflict();
        }
        $this->authCache->invalidateUser($studentId);

        return new ManagedStudentCredential(
            trim($student->getFirstName().' '.$student->getLastName()),
            (string) $membership->getSchoolNumber(),
            $classroom->getName(),
            (string) $student->getUsername(),
            $plain,
        );
    }

    public function enrollmentReference(ClassroomStudentEnrollment $enrollment): string
    {
        return $this->hasher->workspaceReference('student_enrollment', $enrollment->getId());
    }

    private function createOne(User $actor, Institution $institution, Classroom $classroom, ManagedStudentInput $input, string $number): ManagedStudentCredential
    {
        $plain = $this->passwords->generate();
        $institutionId = $institution->getId();
        $yearId = $classroom->getAcademicYear()->getId();
        $classroomId = $classroom->getId();

        try {
            /** @var array{user: User, credential: ManagedStudentCredential} $created */
            $created = $this->entityManager->wrapInTransaction(function () use ($actor, $input, $number, $plain, $institutionId, $yearId, $classroomId): array {
                $locked = $this->lockScope($institutionId, $yearId, $classroomId);
                $this->assertOpen($locked['institution'], $locked['year'], $locked['classroom']);
                $capacity = $locked['classroom']->getCapacity();
                if (null !== $capacity && $this->classrooms->countActiveEnrollments($locked['classroom']) >= $capacity) {
                    throw ManagedStudentException::capacity();
                }
                if ($this->schoolNumberTaken($locked['institution'], $number)) {
                    throw ManagedStudentException::duplicateSchoolNumber($number);
                }

                $user = $this->newUser($locked['institution'], $input, $number, $plain);
                $this->users->save($user, false);
                $now = $this->clock->now();
                $profile = StudentProfile::createForStudent($user, $locked['classroom']->getGradeLevel(), $now);
                $profile->applyProfileDetails($locked['classroom']->getGradeLevel(), $locked['institution']->getName(), null, null, $now, true);
                $this->entityManager->persist($profile);
                $membership = InstitutionMembership::createActive($locked['institution'], $user, InstitutionMembershipRole::Student, $now);
                $membership->assignSchoolNumber($number, $now);
                $this->memberships->save($membership, false);
                $this->entityManager->flush();

                try {
                    $enrollment = $this->enrollments->enrollAcceptedStudent($locked['classroom'], $membership);
                } catch (ClassroomStudentEnrollmentException) {
                    throw ManagedStudentException::unavailable();
                }

                $this->audit($actor, $user, SecurityAuditAction::InstitutionManagedStudentCreated, [
                    'source' => 'institution_managed_student',
                    'reason_code' => 'managed_student_create',
                    'institution_id' => $locked['institution']->getId()->toRfc4122(),
                    'academic_year_id' => $locked['year']->getId()->toRfc4122(),
                    'classroom_id' => $locked['classroom']->getId()->toRfc4122(),
                    'membership_id' => $membership->getId()->toRfc4122(),
                    'enrollment_id' => $enrollment->getId()->toRfc4122(),
                    'membership_role' => InstitutionMembershipRole::Student->value,
                    'parent_notice_confirmed' => true,
                ]);
                $this->entityManager->flush();

                return [
                    'user' => $user,
                    'credential' => new ManagedStudentCredential(
                        trim($user->getFirstName().' '.$user->getLastName()),
                        $number,
                        $locked['classroom']->getName(),
                        (string) $user->getUsername(),
                        $plain,
                    ),
                ];
            });
        } catch (UniqueConstraintViolationException|DuplicateUsernameException) {
            $this->resetManager();
            throw ManagedStudentException::duplicateSchoolNumber($number);
        } catch (DeadlockException|LockWaitTimeoutException) {
            $this->resetManager();
            throw ManagedStudentException::conflict();
        } catch (\InvalidArgumentException $exception) {
            $this->resetManager();
            throw ManagedStudentException::invalid('Ad ve soyad geçerli olmalı: '.$exception->getMessage());
        } catch (ManagedStudentException $exception) {
            $this->resetManager();
            throw $exception;
        }

        $this->authCache->invalidateMembership($created['user']->getId(), $institutionId);
        $this->authCache->invalidateClassroom($classroomId);
        $this->authCache->invalidateStudentEnrollment($created['user']->getId(), $classroomId);

        return $created['credential'];
    }

    private function newUser(Institution $institution, ManagedStudentInput $input, string $number, #[\SensitiveParameter] string $plain): User
    {
        $base = $this->institutionCode($institution).'.'.$this->usernames->slug($number);
        $candidate = $base;
        for ($suffix = 2; $this->users->existsWithUsername($candidate); ++$suffix) {
            $candidate = $base.'.'.$suffix;
        }

        return $this->userFactory->createInstitutionManagedStudent($candidate, $plain, $input->firstName, $input->lastName);
    }

    /**
     * Short, stable prefix from the institution name: initials of up to four words
     * ("Atatürk Ortaokulu Kadıköy" → "aok"), or the first six letters of a one-word name.
     */
    private function institutionCode(Institution $institution): string
    {
        $words = array_values(array_filter(explode('.', $this->usernames->slug($institution->getName())), static fn (string $w): bool => '' !== $w));
        if (\count($words) >= 2) {
            $code = '';
            foreach (\array_slice($words, 0, 4) as $word) {
                $code .= $word[0];
            }
        } else {
            $code = substr($words[0] ?? 'kurum', 0, 6);
        }
        $code = (string) preg_replace('/[^a-z0-9]/', '', $code);

        return \strlen($code) >= 2 ? $code : 'k'.$code.'x';
    }

    public static function normalizeSchoolNumber(string $raw): ?string
    {
        $value = mb_strtoupper(trim($raw), 'UTF-8');
        if ('' === $value || mb_strlen($value) > self::SCHOOL_NUMBER_MAX || 1 !== preg_match('/^[0-9A-Z][0-9A-Z-]*$/', $value)) {
            return null;
        }

        return $value;
    }

    private function schoolNumberTaken(Institution $institution, string $number): bool
    {
        return null !== $this->entityManager->createQueryBuilder()
            ->select('m.id')
            ->from(InstitutionMembership::class, 'm')
            ->andWhere('m.institution = :institution')
            ->andWhere('m.schoolNumber = :number')
            ->setParameter('institution', $institution->getId(), 'uuid')
            ->setParameter('number', $number)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    private function assertLeader(User $actor, Institution $institution): void
    {
        if (!$this->activeVerifiedUserPolicy->isActiveAndVerified($actor)) {
            throw ManagedStudentException::unauthorized();
        }
        if (InstitutionStatus::Active !== $institution->getStatus()) {
            throw ManagedStudentException::unavailable();
        }
        $membership = $this->freshEntities->findFreshMembershipForUser($actor->getId(), $institution->getId());
        if (!$membership instanceof InstitutionMembership
            || InstitutionMembershipStatus::Active !== $membership->getStatus()
            || !\in_array($membership->getRole(), [InstitutionMembershipRole::Owner, InstitutionMembershipRole::Manager], true)) {
            throw ManagedStudentException::unauthorized();
        }
    }

    private function assertOpen(Institution $institution, AcademicYear $year, Classroom $classroom): void
    {
        if (!$classroom->getInstitution()->getId()->equals($institution->getId())
            || !$classroom->getAcademicYear()->getId()->equals($year->getId())) {
            throw ManagedStudentException::notFound();
        }
        if (InstitutionStatus::Active !== $institution->getStatus()
            || AcademicYearStatus::Active !== $year->getStatus()
            || ClassroomStatus::Active !== $classroom->getStatus()) {
            throw ManagedStudentException::unavailable();
        }
    }

    /**
     * @return array{institution: Institution, year: AcademicYear, classroom: Classroom}
     */
    private function lockScope(Uuid $institutionId, Uuid $yearId, Uuid $classroomId): array
    {
        $institution = $this->freshEntities->findFreshLockedInstitution($institutionId, LockMode::PESSIMISTIC_WRITE);
        $year = $this->freshEntities->findFreshLockedAcademicYear($yearId, LockMode::PESSIMISTIC_WRITE);
        $classroom = $this->freshEntities->findFreshLockedClassroom($classroomId, LockMode::PESSIMISTIC_WRITE);
        if (!$institution instanceof Institution || !$year instanceof AcademicYear || !$classroom instanceof Classroom) {
            throw ManagedStudentException::notFound();
        }

        return ['institution' => $institution, 'year' => $year, 'classroom' => $classroom];
    }

    private function classroomInInstitution(Institution $institution, string $reference): ?Classroom
    {
        $reference = strtolower(trim($reference));
        if (1 !== preg_match('/^[0-9a-f]{20}$/', $reference)) {
            return null;
        }
        /** @var list<Classroom> $classrooms */
        $classrooms = $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Classroom::class, 'c')
            ->andWhere('c.institution = :institution')
            ->setParameter('institution', $institution->getId(), 'uuid')
            ->getQuery()
            ->getResult();
        foreach ($classrooms as $classroom) {
            if (hash_equals($this->hasher->workspaceReference('classroom', $classroom->getId()), $reference)) {
                return $classroom;
            }
        }

        return null;
    }

    private function enrollmentInClassroom(Classroom $classroom, string $reference): ?ClassroomStudentEnrollment
    {
        $reference = strtolower(trim($reference));
        if (1 !== preg_match('/^[0-9a-f]{20}$/', $reference)) {
            return null;
        }
        /** @var list<ClassroomStudentEnrollment> $enrollments */
        $enrollments = $this->entityManager->createQueryBuilder()
            ->select('e')
            ->from(ClassroomStudentEnrollment::class, 'e')
            ->andWhere('e.classroom = :classroom')
            ->andWhere('e.status = :status')
            ->setParameter('classroom', $classroom->getId(), 'uuid')
            ->setParameter('status', StudentEnrollmentStatus::Active)
            ->getQuery()
            ->getResult();
        foreach ($enrollments as $enrollment) {
            if (hash_equals($this->enrollmentReference($enrollment), $reference)) {
                return $enrollment;
            }
        }

        return null;
    }

    /**
     * @param array<string, scalar|null> $metadata
     */
    private function audit(User $actor, User $subject, SecurityAuditAction $action, array $metadata): void
    {
        $this->auditRecorder->record(new SecurityAuditContext(
            action: $action,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $actor,
            subjectUser: $subject,
            metadata: $metadata,
            captureRequestHashes: false,
        ), false);
    }

    private function resetManager(): void
    {
        if (!$this->entityManager->isOpen()) {
            return;
        }
        $this->entityManager->clear();
    }
}
