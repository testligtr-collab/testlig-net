<?php

declare(strict_types=1);

namespace App\Entity;

use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * M05 şube yöneticisi: an institution member (staff or teacher) who may see one branch's
 * classrooms and rosters in the read-only branch panel. Grants no institution-wide right.
 */
#[ORM\Entity]
#[ORM\Table(name: 'institution_branch_managers')]
#[ORM\UniqueConstraint(name: 'uniq_branch_manager', columns: ['branch_id', 'membership_id'])]
class InstitutionBranchManager
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'branch_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private InstitutionBranch $branch;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'membership_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private InstitutionMembership $membership;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'assigned_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $assignedBy;

    #[ORM\Column(name: 'assigned_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $assignedAt;

    public function __construct(InstitutionBranch $branch, InstitutionMembership $membership, User $assignedBy, \DateTimeImmutable $now)
    {
        $this->id = Uuid::v7();
        $this->branch = $branch;
        $this->membership = $membership;
        $this->assignedBy = $assignedBy;
        $this->assignedAt = UtcInstant::ensure($now);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getBranch(): InstitutionBranch
    {
        return $this->branch;
    }

    public function getMembership(): InstitutionMembership
    {
        return $this->membership;
    }

    public function getAssignedAt(): \DateTimeImmutable
    {
        return $this->assignedAt;
    }
}
