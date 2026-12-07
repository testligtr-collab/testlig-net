<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\HomeworkAssignment;
use App\Entity\HomeworkSubmission;
use App\Enum\HomeworkAssignmentStatus;
use App\Enum\HomeworkSubmissionStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<HomeworkAssignment>
 */
final class HomeworkAssignmentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, HomeworkAssignment::class);
    }

    /**
     * One row per classroom assignment. Draft submissions are excluded from the count.
     *
     * @return list<array{
     *     title: string,
     *     institutionName: string,
     *     classroomName: string,
     *     status: HomeworkAssignmentStatus|string,
     *     dueAt: \DateTimeImmutable|string,
     *     submissionCount: int|string
     * }>
     */
    public function adminOverviewRows(int $offset, int $limit): array
    {
        /** @var list<array{
         *     title: string,
         *     institutionName: string,
         *     classroomName: string,
         *     status: HomeworkAssignmentStatus|string,
         *     dueAt: \DateTimeImmutable|string,
         *     submissionCount: int|string
         * }> $rows
         */
        $rows = $this->createQueryBuilder('assignment')
            ->select(
                'assignment.title AS title',
                'institution.name AS institutionName',
                'classroom.name AS classroomName',
                'assignment.status AS status',
                'assignment.dueAt AS dueAt',
                '(SELECT COUNT(submission.id) FROM '.HomeworkSubmission::class.' submission WHERE IDENTITY(submission.assignment) = assignment.id AND submission.status = :submitted) AS submissionCount',
            )
            ->innerJoin('assignment.institution', 'institution')
            ->innerJoin('assignment.classroom', 'classroom')
            ->andWhere('assignment.status = :assigned')
            ->setParameter('assigned', HomeworkAssignmentStatus::Assigned)
            ->setParameter('submitted', HomeworkSubmissionStatus::Submitted)
            ->orderBy('assignment.assignedAt', 'DESC')
            ->addOrderBy('assignment.id', 'DESC')
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getScalarResult();

        return $rows;
    }

    public function countAssignedForAdminOverview(): int
    {
        return (int) $this->createQueryBuilder('assignment')
            ->select('COUNT(assignment.id)')
            ->andWhere('assignment.status = :assigned')
            ->setParameter('assigned', HomeworkAssignmentStatus::Assigned)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
