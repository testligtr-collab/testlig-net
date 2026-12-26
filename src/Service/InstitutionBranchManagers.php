<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\SecurityAuditContext;
use App\Entity\Classroom;
use App\Entity\ClassroomStudentEnrollment;
use App\Entity\InstitutionBranch;
use App\Entity\InstitutionBranchClassroom;
use App\Entity\InstitutionBranchManager;
use App\Entity\InstitutionMembership;
use App\Entity\User;
use App\Enum\InstitutionBranchStatus;
use App\Enum\InstitutionMembershipRole;
use App\Enum\InstitutionMembershipStatus;
use App\Enum\InstitutionStatus;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Enum\StudentEnrollmentStatus;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * M05 şube yöneticisi. A SuperAdmin names an active staff or teacher member of the branch's
 * institution as manager of that branch. The manager then sees, read-only, only the classrooms
 * linked to that branch and their pupils' names. Nothing here widens any institution-wide right:
 * every read re-checks that the user is an active member with an active link to an active branch
 * of an active institution, and that the classroom is linked to that very branch.
 */
final class InstitutionBranchManagers
{
    public const LIST_LIMIT = 300;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ActiveVerifiedUserPolicy $activeUsers,
        private readonly SecurityAuditRecorder $audit,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @return list<array{id: string, name: string, role: string}>
     */
    public function managersOf(Uuid $branchId): array
    {
        /** @var list<InstitutionBranchManager> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('m', 'ms', 'u')
            ->from(InstitutionBranchManager::class, 'm')
            ->join('m.membership', 'ms')
            ->join('ms.user', 'u')
            ->where('m.branch = :branch')
            ->setParameter('branch', $branchId, 'uuid')
            ->orderBy('u.firstName', 'ASC')
            ->getQuery()
            ->getResult();

        return array_map(static fn (InstitutionBranchManager $row): array => [
            'id' => $row->getMembership()->getId()->toRfc4122(),
            'name' => trim($row->getMembership()->getUser()->getFirstName().' '.$row->getMembership()->getUser()->getLastName()),
            'role' => InstitutionMembershipRole::Teacher === $row->getMembership()->getRole() ? 'Öğretmen' : 'Personel',
        ], $rows);
    }

    /**
     * Active staff and teacher members of the branch's institution who are not managers of it yet.
     *
     * @return list<array{id: string, name: string, role: string}>
     */
    public function candidates(InstitutionBranch $branch): array
    {
        /** @var list<InstitutionMembership> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('ms', 'u')
            ->from(InstitutionMembership::class, 'ms')
            ->join('ms.user', 'u')
            ->leftJoin(InstitutionBranchManager::class, 'm', 'WITH', 'm.membership = ms AND m.branch = :branch')
            ->where('ms.institution = :institution')
            ->andWhere('ms.status = :active')
            ->andWhere('ms.role IN (:roles)')
            ->andWhere('m.id IS NULL')
            ->setParameter('branch', $branch->getId(), 'uuid')
            ->setParameter('institution', $branch->getInstitution()->getId(), 'uuid')
            ->setParameter('active', InstitutionMembershipStatus::Active)
            ->setParameter('roles', [InstitutionMembershipRole::Staff, InstitutionMembershipRole::Teacher])
            ->orderBy('u.firstName', 'ASC')
            ->setMaxResults(self::LIST_LIMIT)
            ->getQuery()
            ->getResult();

        return array_map(static fn (InstitutionMembership $row): array => [
            'id' => $row->getId()->toRfc4122(),
            'name' => trim($row->getUser()->getFirstName().' '.$row->getUser()->getLastName()),
            'role' => InstitutionMembershipRole::Teacher === $row->getRole() ? 'Öğretmen' : 'Personel',
        ], $rows);
    }

    /**
     * @throws \DomainException with a Turkish message
     */
    public function assign(User $actor, Uuid $branchId, Uuid $membershipId): void
    {
        $branch = $this->requireBranch($actor, $branchId);
        if (InstitutionBranchStatus::Active !== $branch->getStatus()) {
            throw new \DomainException('Yalnız aktif şubeye yönetici atanabilir.');
        }
        $membership = $this->entityManager->find(InstitutionMembership::class, $membershipId);
        if (!$membership instanceof InstitutionMembership
            || !$membership->getInstitution()->getId()->equals($branch->getInstitution()->getId())
            || InstitutionMembershipStatus::Active !== $membership->getStatus()
            || !\in_array($membership->getRole(), [InstitutionMembershipRole::Staff, InstitutionMembershipRole::Teacher], true)
        ) {
            throw new \DomainException('Kişi bu şubenin kurumunda aktif personel ya da öğretmen değil.');
        }
        if (null !== $this->entityManager->getRepository(InstitutionBranchManager::class)->findOneBy(['branch' => $branch, 'membership' => $membership])) {
            throw new \DomainException('Bu kişi zaten bu şubenin yöneticisi.');
        }
        $this->entityManager->persist(new InstitutionBranchManager($branch, $membership, $actor, \DateTimeImmutable::createFromInterface($this->clock->now())));
        $this->record(SecurityAuditAction::BranchManagerAssigned, $actor, $branch, $membership);
        $this->entityManager->flush();
    }

    /**
     * @throws \DomainException with a Turkish message
     */
    public function unassign(User $actor, Uuid $branchId, Uuid $membershipId): void
    {
        $branch = $this->requireBranch($actor, $branchId);
        $row = $this->entityManager->getRepository(InstitutionBranchManager::class)->findOneBy(['branch' => $branch, 'membership' => $membershipId]);
        if (!$row instanceof InstitutionBranchManager) {
            throw new \DomainException('Bu kişi bu şubenin yöneticisi değil.');
        }
        $membership = $row->getMembership();
        $this->entityManager->remove($row);
        $this->record(SecurityAuditAction::BranchManagerRemoved, $actor, $branch, $membership);
        $this->entityManager->flush();
    }

    /**
     * Branches the user may open in the branch panel right now.
     *
     * @return list<InstitutionBranch>
     */
    public function branchesFor(User $user): array
    {
        if (!$this->activeUsers->isActiveAndVerified($user)) {
            return [];
        }
        /** @var list<InstitutionBranchManager> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('m', 'b', 'ms', 'i')
            ->from(InstitutionBranchManager::class, 'm')
            ->join('m.branch', 'b')
            ->join('m.membership', 'ms')
            ->join('b.institution', 'i')
            ->where('ms.user = :user')
            ->andWhere('ms.status = :memberActive')
            ->andWhere('ms.role IN (:roles)')
            ->andWhere('b.status = :branchActive')
            ->andWhere('i.status = :institutionActive')
            ->andWhere('ms.institution = b.institution')
            ->setParameter('user', $user->getId(), 'uuid')
            ->setParameter('memberActive', InstitutionMembershipStatus::Active)
            ->setParameter('roles', [InstitutionMembershipRole::Staff, InstitutionMembershipRole::Teacher])
            ->setParameter('branchActive', InstitutionBranchStatus::Active)
            ->setParameter('institutionActive', InstitutionStatus::Active)
            ->orderBy('b.name', 'ASC')
            ->getQuery()
            ->getResult();

        return array_map(static fn (InstitutionBranchManager $row): InstitutionBranch => $row->getBranch(), $rows);
    }

    public function managedBranch(User $user, string $branchId): ?InstitutionBranch
    {
        if (!Uuid::isValid($branchId)) {
            return null;
        }
        foreach ($this->branchesFor($user) as $branch) {
            if ($branch->getId()->equals(Uuid::fromString($branchId))) {
                return $branch;
            }
        }

        return null;
    }

    /**
     * @return list<array{id: string, name: string, grade: int, year: string, students: int}>
     */
    public function classroomsOf(InstitutionBranch $branch): array
    {
        /** @var list<InstitutionBranchClassroom> $links */
        $links = $this->entityManager->createQueryBuilder()
            ->select('l', 'c', 'y')
            ->from(InstitutionBranchClassroom::class, 'l')
            ->join('l.classroom', 'c')
            ->join('c.academicYear', 'y')
            ->where('l.branch = :branch')
            ->andWhere('c.institution = :institution')
            ->setParameter('branch', $branch->getId(), 'uuid')
            ->setParameter('institution', $branch->getInstitution()->getId(), 'uuid')
            ->orderBy('c.gradeLevel', 'ASC')
            ->addOrderBy('c.name', 'ASC')
            ->setMaxResults(self::LIST_LIMIT)
            ->getQuery()
            ->getResult();
        $rows = [];
        foreach ($links as $link) {
            $classroom = $link->getClassroom();
            $rows[] = [
                'id' => $classroom->getId()->toRfc4122(),
                'name' => $classroom->getName(),
                'grade' => $classroom->getGradeLevel()->value,
                'year' => $classroom->getAcademicYear()->getName(),
                'students' => \count($this->activeEnrollments($classroom)),
            ];
        }

        return $rows;
    }

    /**
     * The classroom, only when it is linked to this branch of the same institution.
     */
    public function classroomIn(InstitutionBranch $branch, string $classroomId): ?Classroom
    {
        if (!Uuid::isValid($classroomId)) {
            return null;
        }
        $link = $this->entityManager->find(InstitutionBranchClassroom::class, Uuid::fromString($classroomId));
        if (!$link instanceof InstitutionBranchClassroom
            || !$link->getBranch()->getId()->equals($branch->getId())
            || !$link->getClassroom()->getInstitution()->getId()->equals($branch->getInstitution()->getId())
        ) {
            return null;
        }

        return $link->getClassroom();
    }

    /**
     * Names of the classroom's active pupils; no e-mail, no other personal data.
     *
     * @return list<string>
     */
    public function rosterOf(Classroom $classroom): array
    {
        $names = [];
        foreach ($this->activeEnrollments($classroom) as $enrollment) {
            $user = $enrollment->getStudentMembership()->getUser();
            $names[] = trim($user->getFirstName().' '.$user->getLastName());
        }
        sort($names);

        return $names;
    }

    /**
     * @return list<ClassroomStudentEnrollment>
     */
    private function activeEnrollments(Classroom $classroom): array
    {
        /** @var list<ClassroomStudentEnrollment> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('e', 'ms', 'u')
            ->from(ClassroomStudentEnrollment::class, 'e')
            ->join('e.studentMembership', 'ms')
            ->join('ms.user', 'u')
            ->where('e.classroom = :classroom')
            ->andWhere('e.status = :active')
            ->andWhere('ms.status = :memberActive')
            ->setParameter('classroom', $classroom->getId(), 'uuid')
            ->setParameter('active', StudentEnrollmentStatus::Active)
            ->setParameter('memberActive', InstitutionMembershipStatus::Active)
            ->setMaxResults(500)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    private function requireBranch(User $actor, Uuid $branchId): InstitutionBranch
    {
        if (!$this->activeUsers->isActiveVerifiedSuperAdmin($actor)) {
            throw new \DomainException('Bu işlemi yalnız Süper Yönetici yapabilir.');
        }
        $branch = $this->entityManager->find(InstitutionBranch::class, $branchId);
        if (!$branch instanceof InstitutionBranch) {
            throw new \DomainException('Şube bulunamadı.');
        }

        return $branch;
    }

    private function record(SecurityAuditAction $action, User $actor, InstitutionBranch $branch, InstitutionMembership $membership): void
    {
        $this->audit->record(new SecurityAuditContext(
            action: $action,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $actor,
            subjectUser: $membership->getUser(),
            metadata: [
                'resource_type' => 'institution_branch',
                'resource_id' => $branch->getId()->toRfc4122(),
                'membership_id' => $membership->getId()->toRfc4122(),
                'institution_id' => $branch->getInstitution()->getId()->toRfc4122(),
            ],
            captureRequestHashes: false,
        ), false);
    }
}
