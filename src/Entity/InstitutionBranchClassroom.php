<?php

declare(strict_types=1);

namespace App\Entity;

use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * M05 şube–sınıf bağı: which branch (campus) a classroom belongs to. A classroom has at most one
 * branch, and only one of its own institution. Kept apart from the classroom row; the link gives
 * no membership, role or access, it only groups classrooms by campus.
 */
#[ORM\Entity]
#[ORM\Table(name: 'institution_branch_classrooms')]
class InstitutionBranchClassroom
{
    #[ORM\Id]
    #[ORM\OneToOne]
    #[ORM\JoinColumn(name: 'classroom_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Classroom $classroom;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'branch_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private InstitutionBranch $branch;

    #[ORM\Column(name: 'assigned_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $assignedAt;

    public function __construct(Classroom $classroom, InstitutionBranch $branch, \DateTimeImmutable $now)
    {
        if (!$classroom->getInstitution()->getId()->equals($branch->getInstitution()->getId())) {
            throw new \InvalidArgumentException('Branch and classroom must belong to the same institution.');
        }
        $this->classroom = $classroom;
        $this->branch = $branch;
        $this->assignedAt = UtcInstant::ensure($now);
    }

    public function getClassroom(): Classroom
    {
        return $this->classroom;
    }

    public function getBranch(): InstitutionBranch
    {
        return $this->branch;
    }

    public function getAssignedAt(): \DateTimeImmutable
    {
        return $this->assignedAt;
    }
}
