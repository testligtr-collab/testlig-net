<?php

declare(strict_types=1);

namespace App\Service\PersonalWorkspace;

use App\Dto\SecurityAuditContext;
use App\Entity\Institution;
use App\Entity\InstitutionMembership;
use App\Entity\User;
use App\Enum\InstitutionMembershipRole;
use App\Enum\InstitutionMembershipStatus;
use App\Enum\InstitutionStatus;
use App\Enum\InstitutionType;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Enum\UserRole;
use App\Repository\InstitutionMembershipRepository;
use App\Repository\InstitutionRepository;
use App\Security\InstitutionAuthorizationCacheInvalidator;
use App\Service\AcademicYearManager;
use App\Service\ActiveVerifiedUserPolicy;
use App\Service\InstitutionNameNormalizer;
use App\Service\SecurityAuditRecorder;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Görev 83 (Hüseyin, 24.12.2026): a teacher without a school opens their own classes.
 *
 * The workspace is an Institution of type personal_teacher with the teacher as the only
 * owner and an active academic year. Questions and tests published inside it are for the
 * teacher's own classes only ("kişisel kullanım"); the platform pool gets them only through
 * a Super Admin copy. Classroom and student caps keep it a small personal space.
 */
final class PersonalTeacherWorkspace
{
    public const MAX_CLASSROOMS = 5;
    public const MAX_STUDENTS = 200;
    /** Görev 83 (Hüseyin, 24.12.2026): a closed workspace can be reopened for 90 days, then it is purged. */
    public const PURGE_AFTER_DAYS = 90;

    private const TEACHER_ROLES = [UserRole::Teacher, UserRole::ExpertTeacher, UserRole::HeadTeacher];

    public function __construct(
        private readonly InstitutionRepository $institutions,
        private readonly InstitutionMembershipRepository $memberships,
        private readonly InstitutionNameNormalizer $names,
        private readonly AcademicYearManager $academicYears,
        private readonly ActiveVerifiedUserPolicy $actors,
        private readonly SecurityAuditRecorder $audit,
        private readonly InstitutionAuthorizationCacheInvalidator $authCache,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
    }

    public function canOpen(User $teacher): bool
    {
        if (!$this->actors->isActiveAndVerified($teacher)) {
            return false;
        }
        foreach (self::TEACHER_ROLES as $role) {
            if (\in_array($role->value, $teacher->getRoles(), true)) {
                return true;
            }
        }

        return false;
    }

    public function find(User $teacher): ?Institution
    {
        /** @var list<InstitutionMembership> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('m', 'i')
            ->from(InstitutionMembership::class, 'm')
            ->innerJoin('m.institution', 'i')
            ->andWhere('m.user = :u')->setParameter('u', $teacher->getId(), 'uuid')
            ->andWhere('m.role = :owner')->setParameter('owner', InstitutionMembershipRole::Owner)
            ->andWhere('m.status = :active')->setParameter('active', InstitutionMembershipStatus::Active)
            ->andWhere('i.type = :type')->setParameter('type', InstitutionType::Personal)
            ->setMaxResults(1)
            ->getQuery()
            ->getResult();

        return [] === $rows ? null : $rows[0]->getInstitution();
    }

    /**
     * Returns the teacher's workspace, creating it on first use.
     *
     * @throws PersonalWorkspaceException
     */
    public function open(User $teacher): Institution
    {
        $existing = $this->find($teacher);
        if ($existing instanceof Institution) {
            return $existing;
        }
        if (!$this->canOpen($teacher)) {
            throw new PersonalWorkspaceException('Kişisel sınıf açmak için onaylı öğretmen hesabı gerekir.');
        }

        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $base = trim($teacher->getFirstName().' '.$teacher->getLastName()).' öğretmenin sınıfları';
        $name = $base;
        for ($i = 2; $this->institutions->existsWithSlug($this->names->normalize($name)['slug']); ++$i) {
            $name = $base.' '.$i;
        }
        $normalized = $this->names->normalize($name);

        $institution = $this->entityManager->wrapInTransaction(function () use ($teacher, $normalized, $now): Institution {
            $institution = Institution::create(
                name: $normalized['name'],
                normalizedName: $normalized['normalizedName'],
                slug: $normalized['slug'],
                type: InstitutionType::Personal,
                now: $now,
            );
            $institution->transitionTo(InstitutionStatus::Active, $now);
            $this->institutions->save($institution, false);
            $membership = InstitutionMembership::createActive($institution, $teacher, InstitutionMembershipRole::Owner, $now);
            $this->memberships->save($membership, false);
            $this->audit->record(new SecurityAuditContext(
                action: SecurityAuditAction::InstitutionCreated,
                actorType: SecurityAuditActorType::User,
                outcome: SecurityAuditOutcome::Success,
                actorUser: $teacher,
                subjectUser: $teacher,
                metadata: [
                    'source' => 'personal_teacher_workspace',
                    'reason_code' => 'personal_workspace_open',
                    'institution_id' => $institution->getId()->toRfc4122(),
                    'institution_type' => InstitutionType::Personal->value,
                    'membership_role' => InstitutionMembershipRole::Owner->value,
                    'new_status' => InstitutionStatus::Active->value,
                ],
                captureRequestHashes: false,
            ), false);
            $this->entityManager->flush();

            return $institution;
        });
        $this->authCache->invalidateInstitution($institution->getId());
        $this->authCache->invalidateMembership($teacher->getId(), $institution->getId());

        [$starts, $ends, $label] = self::schoolYear($now);
        $year = $this->academicYears->createPlanned($institution, $teacher, $label, $starts, $ends, 'personal_workspace_open');
        $this->academicYears->activate($year, $teacher, 'personal_workspace_open');

        return $institution;
    }

    /**
     * Closes the teacher's workspace: classes, questions and tests stop being visible at once.
     * It stays reopenable for PURGE_AFTER_DAYS days; after that app:personal-workspace:purge removes it.
     *
     * @throws PersonalWorkspaceException
     */
    public function close(User $teacher): \DateTimeImmutable
    {
        $institution = $this->find($teacher);
        if (!$institution instanceof Institution || InstitutionStatus::Active !== $institution->getStatus()) {
            throw new PersonalWorkspaceException('Açık bir kişisel alanın yok.');
        }
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $purgeAfter = $now->modify('+'.self::PURGE_AFTER_DAYS.' days');
        $this->changeStatus($teacher, $institution, InstitutionStatus::Suspended, $purgeAfter, 'personal_workspace_close', $now);

        return $purgeAfter;
    }

    /**
     * @throws PersonalWorkspaceException
     */
    public function reopen(User $teacher): void
    {
        $institution = $this->find($teacher);
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $purgeAfter = $institution?->getClosurePurgeAfter();
        if (!$institution instanceof Institution
            || InstitutionStatus::Suspended !== $institution->getStatus()
            || null === $purgeAfter
            || $purgeAfter <= $now) {
            throw new PersonalWorkspaceException('Kişisel alanın yeniden açılamıyor.');
        }
        if (!$this->canOpen($teacher)) {
            throw new PersonalWorkspaceException('Kişisel alanı açmak için onaylı öğretmen hesabı gerekir.');
        }
        $this->changeStatus($teacher, $institution, InstitutionStatus::Active, null, 'personal_workspace_reopen', $now);
    }

    private function changeStatus(User $teacher, Institution $institution, InstitutionStatus $target, ?\DateTimeImmutable $purgeAfter, string $reason, \DateTimeImmutable $now): void
    {
        $this->entityManager->wrapInTransaction(function () use ($teacher, $institution, $target, $purgeAfter, $reason, $now): void {
            $previous = $institution->getStatus();
            $institution->transitionTo($target, $now);
            $institution->scheduleClosurePurge($purgeAfter, $now);
            $this->audit->record(new SecurityAuditContext(
                action: SecurityAuditAction::InstitutionStatusChanged,
                actorType: SecurityAuditActorType::User,
                outcome: SecurityAuditOutcome::Success,
                actorUser: $teacher,
                metadata: [
                    'source' => 'personal_teacher_workspace',
                    'reason_code' => $reason,
                    'institution_id' => $institution->getId()->toRfc4122(),
                    'institution_type' => InstitutionType::Personal->value,
                    'previous_status' => $previous->value,
                    'new_status' => $target->value,
                ],
                captureRequestHashes: false,
            ), false);
            $this->entityManager->flush();
        });
        $this->authCache->invalidateInstitution($institution->getId());
        $this->authCache->invalidateMembership($teacher->getId(), $institution->getId());
    }

    public static function isPersonal(?Institution $institution): bool
    {
        return null !== $institution && InstitutionType::Personal === $institution->getType();
    }

    /**
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable, 2: string}
     */
    private static function schoolYear(\DateTimeImmutable $now): array
    {
        $year = (int) $now->format('Y');
        $start = (int) $now->format('n') >= 7 ? $year : $year - 1;

        return [
            new \DateTimeImmutable($start.'-09-01'),
            new \DateTimeImmutable(($start + 1).'-06-30'),
            $start.'-'.($start + 1).' eğitim yılı',
        ];
    }
}
