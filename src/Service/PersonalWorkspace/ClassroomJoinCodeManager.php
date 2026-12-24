<?php

declare(strict_types=1);

namespace App\Service\PersonalWorkspace;

use App\Dto\SecurityAuditContext;
use App\Entity\Classroom;
use App\Entity\ClassroomJoinCode;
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
use App\Enum\UserRole;
use App\Exception\ClassroomStudentEnrollmentException;
use App\Repository\InstitutionMembershipRepository;
use App\Repository\StudentProfileRepository;
use App\Security\InstitutionAuthorizationCacheInvalidator;
use App\Service\ActiveVerifiedUserPolicy;
use App\Service\ClassroomStudentEnrollmentManager;
use App\Service\InstitutionalFreshEntityLoader;
use App\Service\SecurityAuditRecorder;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * Görev 83 PR T2: a student joins a classroom of a personal teacher workspace with the
 * classroom's join code. Only personal workspaces have codes; schools keep their invites.
 */
final class ClassroomJoinCodeManager
{
    /** No 0/O, 1/I/L so the code is easy to read aloud and type. */
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly InstitutionMembershipRepository $memberships,
        private readonly StudentProfileRepository $profiles,
        private readonly ClassroomStudentEnrollmentManager $enrollments,
        private readonly InstitutionalFreshEntityLoader $freshEntities,
        private readonly ActiveVerifiedUserPolicy $actors,
        private readonly SecurityAuditRecorder $audit,
        private readonly InstitutionAuthorizationCacheInvalidator $authCache,
        private readonly ClockInterface $clock,
        #[Autowire(service: 'limiter.classroom_join_code')]
        private readonly RateLimiterFactory $limiter,
    ) {
    }

    public static function normalize(string $code): string
    {
        return (string) preg_replace('/[^A-Z0-9]/', '', strtoupper(trim($code)));
    }

    public static function display(string $code): string
    {
        return substr($code, 0, 3).'-'.substr($code, 3);
    }

    /**
     * The classroom's code, created on first request. Owner of the personal workspace only.
     *
     * @throws PersonalWorkspaceException
     */
    public function codeFor(User $owner, Classroom $classroom): ClassroomJoinCode
    {
        $this->assertOwner($owner, $classroom);
        $existing = $this->entityManager->getRepository(ClassroomJoinCode::class)->findOneBy(['classroom' => $classroom]);
        if ($existing instanceof ClassroomJoinCode) {
            return $existing;
        }
        $code = new ClassroomJoinCode($classroom, $this->uniqueCode(), \DateTimeImmutable::createFromInterface($this->clock->now()));
        $this->entityManager->persist($code);
        $this->entityManager->flush();

        return $code;
    }

    /**
     * @throws PersonalWorkspaceException
     */
    public function rotate(User $owner, Classroom $classroom): ClassroomJoinCode
    {
        $code = $this->codeFor($owner, $classroom);
        $code->rotate($this->uniqueCode(), \DateTimeImmutable::createFromInterface($this->clock->now()));
        $this->record($owner, $owner, SecurityAuditAction::ClassroomJoinCodeRotated, $classroom, null);
        $this->entityManager->flush();

        return $code;
    }

    /**
     * Read-only lookup for the join page ("Ayşe öğretmenin sınıfları · 5. sınıf").
     */
    public function preview(string $rawCode): ?Classroom
    {
        $code = self::normalize($rawCode);
        if (\strlen($code) < 6 || \strlen($code) > 12) {
            return null;
        }
        $row = $this->entityManager->getRepository(ClassroomJoinCode::class)->findOneBy(['code' => $code]);
        if (!$row instanceof ClassroomJoinCode) {
            return null;
        }
        $classroom = $row->getClassroom();

        return $this->isOpen($classroom) ? $classroom : null;
    }

    /**
     * @throws PersonalWorkspaceException with a message safe to show to the student
     */
    public function join(User $student, string $rawCode, string $clientKey): Classroom
    {
        if (!$this->limiter->create('join:'.$student->getId()->toRfc4122().':'.$clientKey)->consume()->isAccepted()) {
            throw new PersonalWorkspaceException('Çok fazla deneme yaptın. Biraz sonra tekrar dene.');
        }
        if (!$this->actors->isActiveAndVerified($student) || !\in_array(UserRole::Student->value, $student->getRoles(), true)) {
            throw new PersonalWorkspaceException('Sınıfa katılmak için öğrenci hesabıyla giriş yapmalısın.');
        }
        $classroom = $this->preview($rawCode);
        if (!$classroom instanceof Classroom) {
            throw new PersonalWorkspaceException('Bu kodla açık bir sınıf bulunamadı. Kodu öğretmeninden tekrar iste.');
        }
        $profile = $this->profiles->findOneByUserId($student->getId());
        if (!$profile instanceof StudentProfile || !$profile->isOnboardingCompleted()) {
            throw new PersonalWorkspaceException('Önce sınıf bilgini tamamla, sonra kodu gir.');
        }
        if ($profile->getGradeLevel() !== $classroom->getGradeLevel()) {
            throw new PersonalWorkspaceException(\sprintf('Bu sınıf %d. sınıf öğrencileri için. Profilindeki sınıf düzeyini kontrol et.', $classroom->getGradeLevel()->value));
        }

        $institution = $classroom->getInstitution();
        $institutionId = $institution->getId();
        $classroomId = $classroom->getId();
        try {
            $this->entityManager->wrapInTransaction(function () use ($student, $institutionId, $classroomId): void {
                $lockedInstitution = $this->freshEntities->findFreshLockedInstitution($institutionId, LockMode::PESSIMISTIC_WRITE);
                $lockedClassroom = $this->freshEntities->findFreshLockedClassroom($classroomId, LockMode::PESSIMISTIC_WRITE);
                if (!$lockedInstitution instanceof Institution || !$lockedClassroom instanceof Classroom || !$this->isOpen($lockedClassroom)) {
                    throw new PersonalWorkspaceException('Bu sınıf şu an öğrenci kabul etmiyor.');
                }
                $now = \DateTimeImmutable::createFromInterface($this->clock->now());
                $membership = $this->freshEntities->findFreshMembershipForUser($student->getId(), $institutionId, LockMode::PESSIMISTIC_WRITE);
                if ($membership instanceof InstitutionMembership) {
                    if (InstitutionMembershipRole::Student !== $membership->getRole() || InstitutionMembershipStatus::Active !== $membership->getStatus()) {
                        throw new PersonalWorkspaceException('Bu sınıfa katılamazsın.');
                    }
                } else {
                    $membership = InstitutionMembership::createActive($lockedInstitution, $student, InstitutionMembershipRole::Student, $now);
                    $this->memberships->save($membership, false);
                    $this->entityManager->flush();
                }
                if ($this->hasEnrollment($membership, $lockedClassroom)) {
                    throw new PersonalWorkspaceException('Zaten bu sınıftasın.');
                }
                try {
                    $this->enrollments->enrollAcceptedStudent($lockedClassroom, $membership);
                } catch (ClassroomStudentEnrollmentException) {
                    throw new PersonalWorkspaceException('Sınıf dolu ya da bu yıl başka bir sınıfa kayıtlısın.');
                }
                $this->record($student, $student, SecurityAuditAction::ClassroomJoinCodeUsed, $lockedClassroom, $membership);
                $this->entityManager->flush();
            });
        } catch (UniqueConstraintViolationException) {
            throw new PersonalWorkspaceException('Aynı anda başka bir işlem yapıldı. Tekrar dene.');
        }
        $this->authCache->invalidateMembership($student->getId(), $institutionId);
        $this->authCache->invalidateClassroom($classroomId);
        $this->authCache->invalidateStudentEnrollment($student->getId(), $classroomId);

        return $classroom;
    }

    private function hasEnrollment(InstitutionMembership $membership, Classroom $classroom): bool
    {
        return null !== $this->entityManager->createQueryBuilder()
            ->select('e.id')
            ->from(\App\Entity\ClassroomStudentEnrollment::class, 'e')
            ->andWhere('e.studentMembership = :m')->setParameter('m', $membership->getId(), 'uuid')
            ->andWhere('e.classroom = :c')->setParameter('c', $classroom->getId(), 'uuid')
            ->andWhere('e.status = :s')->setParameter('s', StudentEnrollmentStatus::Active)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    private function isOpen(Classroom $classroom): bool
    {
        $institution = $classroom->getInstitution();
        $year = $classroom->getAcademicYear();

        return PersonalTeacherWorkspace::isPersonal($institution)
            && InstitutionStatus::Active === $institution->getStatus()
            && AcademicYearStatus::Active === $year->getStatus()
            && ClassroomStatus::Active === $classroom->getStatus();
    }

    private function assertOwner(User $owner, Classroom $classroom): void
    {
        $institution = $classroom->getInstitution();
        if (!PersonalTeacherWorkspace::isPersonal($institution) || !$this->actors->isActiveAndVerified($owner)) {
            throw new PersonalWorkspaceException('Katılım kodu yalnız kişisel sınıflarda kullanılır.');
        }
        $membership = $this->freshEntities->findFreshMembershipForUser($owner->getId(), $institution->getId());
        if (!$membership instanceof InstitutionMembership
            || InstitutionMembershipRole::Owner !== $membership->getRole()
            || InstitutionMembershipStatus::Active !== $membership->getStatus()) {
            throw new PersonalWorkspaceException('Bu sınıfın katılım kodunu yalnız öğretmeni görebilir.');
        }
    }

    private function uniqueCode(): string
    {
        $repo = $this->entityManager->getRepository(ClassroomJoinCode::class);
        do {
            $code = '';
            for ($i = 0; $i < 6; ++$i) {
                $code .= self::ALPHABET[random_int(0, \strlen(self::ALPHABET) - 1)];
            }
        } while (null !== $repo->findOneBy(['code' => $code]));

        return $code;
    }

    private function record(User $actor, User $subject, SecurityAuditAction $action, Classroom $classroom, ?InstitutionMembership $membership): void
    {
        $metadata = [
            'source' => 'classroom_join_code',
            'reason_code' => 'classroom_join_code',
            'institution_id' => $classroom->getInstitution()->getId()->toRfc4122(),
            'classroom_id' => $classroom->getId()->toRfc4122(),
        ];
        if ($membership instanceof InstitutionMembership) {
            $metadata['membership_id'] = $membership->getId()->toRfc4122();
        }
        $this->audit->record(new SecurityAuditContext(
            action: $action,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $actor,
            subjectUser: $subject,
            metadata: $metadata,
            captureRequestHashes: false,
        ), false);
    }
}
