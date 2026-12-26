<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\SecurityAuditContext;
use App\Entity\Classroom;
use App\Entity\InstitutionBranch;
use App\Entity\InstitutionBranchClassroom;
use App\Entity\User;
use App\Enum\AcademicYearStatus;
use App\Enum\ClassroomStatus;
use App\Enum\InstitutionBranchStatus;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * M05: puts a classroom into a branch of its own institution, or takes it out. The controller
 * already checks ADMIN_BRANCHES_MANAGE; here the actor must also be an active, verified SuperAdmin.
 */
final class InstitutionBranchClassrooms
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
     * @return list<array{id: string, name: string, grade: int, year: string}>
     */
    public function assigned(Uuid $branchId): array
    {
        /** @var list<InstitutionBranchClassroom> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('l', 'c', 'y')
            ->from(InstitutionBranchClassroom::class, 'l')
            ->join('l.classroom', 'c')
            ->join('c.academicYear', 'y')
            ->andWhere('l.branch = :branch')
            ->setParameter('branch', $branchId, 'uuid')
            ->orderBy('c.gradeLevel', 'ASC')
            ->addOrderBy('c.name', 'ASC')
            ->setMaxResults(self::LIST_LIMIT)
            ->getQuery()
            ->getResult();

        return array_map(fn (InstitutionBranchClassroom $row): array => $this->row($row->getClassroom()), $rows);
    }

    /**
     * Active classrooms of the branch's institution (open academic years) that are in no branch yet.
     *
     * @return list<array{id: string, name: string, grade: int, year: string}>
     */
    public function assignable(InstitutionBranch $branch): array
    {
        /** @var list<Classroom> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('c', 'y')
            ->from(Classroom::class, 'c')
            ->join('c.academicYear', 'y')
            ->leftJoin(InstitutionBranchClassroom::class, 'l', 'WITH', 'l.classroom = c')
            ->andWhere('c.institution = :institution')
            ->andWhere('c.status = :active')
            ->andWhere('y.status IN (:years)')
            ->andWhere('l.classroom IS NULL')
            ->setParameter('institution', $branch->getInstitution()->getId(), 'uuid')
            ->setParameter('active', ClassroomStatus::Active)
            ->setParameter('years', [AcademicYearStatus::Planned, AcademicYearStatus::Active])
            ->orderBy('c.gradeLevel', 'ASC')
            ->addOrderBy('c.name', 'ASC')
            ->setMaxResults(self::LIST_LIMIT)
            ->getQuery()
            ->getResult();

        return array_map(fn (Classroom $classroom): array => $this->row($classroom), $rows);
    }

    /**
     * @throws \DomainException with a Turkish message
     */
    public function assign(User $actor, Uuid $branchId, Uuid $classroomId): void
    {
        $branch = $this->requireBranch($actor, $branchId);
        if (InstitutionBranchStatus::Active !== $branch->getStatus()) {
            throw new \DomainException('Yalnız aktif şubeye sınıf eklenebilir.');
        }
        $classroom = $this->entityManager->find(Classroom::class, $classroomId);
        if (!$classroom instanceof Classroom || !$classroom->getInstitution()->getId()->equals($branch->getInstitution()->getId())) {
            throw new \DomainException('Sınıf bu şubenin kurumunda bulunamadı.');
        }
        if (ClassroomStatus::Active !== $classroom->getStatus()) {
            throw new \DomainException('Arşivlenmiş sınıf şubeye eklenemez.');
        }
        if (null !== $this->entityManager->find(InstitutionBranchClassroom::class, $classroom->getId())) {
            throw new \DomainException('Bu sınıf zaten bir şubeye bağlı. Önce oradan çıkar.');
        }
        $this->entityManager->persist(new InstitutionBranchClassroom($classroom, $branch, \DateTimeImmutable::createFromInterface($this->clock->now())));
        $this->record(SecurityAuditAction::BranchClassroomAssigned, $actor, $branch, $classroom);
        $this->entityManager->flush();
    }

    /**
     * @throws \DomainException with a Turkish message
     */
    public function unassign(User $actor, Uuid $branchId, Uuid $classroomId): void
    {
        $branch = $this->requireBranch($actor, $branchId);
        $link = $this->entityManager->find(InstitutionBranchClassroom::class, $classroomId);
        if (!$link instanceof InstitutionBranchClassroom || !$link->getBranch()->getId()->equals($branch->getId())) {
            throw new \DomainException('Bu sınıf bu şubeye bağlı değil.');
        }
        $classroom = $link->getClassroom();
        $this->entityManager->remove($link);
        $this->record(SecurityAuditAction::BranchClassroomRemoved, $actor, $branch, $classroom);
        $this->entityManager->flush();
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

    /**
     * @return array{id: string, name: string, grade: int, year: string}
     */
    private function row(Classroom $classroom): array
    {
        return [
            'id' => $classroom->getId()->toRfc4122(),
            'name' => $classroom->getName(),
            'grade' => $classroom->getGradeLevel()->value,
            'year' => $classroom->getAcademicYear()->getName(),
        ];
    }

    private function record(SecurityAuditAction $action, User $actor, InstitutionBranch $branch, Classroom $classroom): void
    {
        $this->audit->record(new SecurityAuditContext(
            action: $action,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $actor,
            metadata: [
                'resource_type' => 'institution_branch',
                'resource_id' => $branch->getId()->toRfc4122(),
                'classroom_id' => $classroom->getId()->toRfc4122(),
                'institution_id' => $branch->getInstitution()->getId()->toRfc4122(),
            ],
            captureRequestHashes: false,
        ), false);
    }
}
