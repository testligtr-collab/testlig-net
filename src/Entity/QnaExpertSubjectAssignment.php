<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\QnaExpertSubjectAssignmentStatus;
use App\Exception\QnaException;
use App\Repository\QnaExpertSubjectAssignmentRepository;
use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * Admin-managed binding authorizing a ROLE_EXPERT_TEACHER to answer platform Q&A
 * questions for a canonical platform Subject.
 *
 * Revoking transitions status to {@see QnaExpertSubjectAssignmentStatus::Revoked}
 * and preserves historical assignment auditability and existing Q&A records.
 *
 * @internal prefer QnaExpertAssignmentManager
 */
#[ORM\Entity(repositoryClass: QnaExpertSubjectAssignmentRepository::class)]
#[ORM\Table(name: 'qna_expert_subject_assignments')]
#[ORM\Index(name: 'idx_qna_exp_subj_expert_status', columns: ['expert_id', 'status'])]
#[ORM\Index(name: 'idx_qna_exp_subj_subject_status', columns: ['canonical_subject_id', 'status'])]
#[ORM\Index(name: 'idx_qna_exp_subj_assigned_by', columns: ['assigned_by_id'])]
#[ORM\Index(name: 'idx_qna_exp_subj_revoked_by', columns: ['revoked_by_id'])]
#[ORM\Index(name: 'idx_qna_exp_subj_assigned_at', columns: ['assigned_at', 'id'])]
class QnaExpertSubjectAssignment
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[Ignore]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'expert_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private User $expert;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'canonical_subject_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private Subject $canonicalSubject;

    #[ORM\Column(length: 32, enumType: QnaExpertSubjectAssignmentStatus::class)]
    private QnaExpertSubjectAssignmentStatus $status;

    #[Ignore]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'assigned_by_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private User $assignedBy;

    #[ORM\Column(name: 'assigned_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $assignedAt;

    #[Ignore]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'revoked_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'RESTRICT')]
    private ?User $revokedBy = null;

    #[ORM\Column(name: 'revoked_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $revokedAt = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    private function __construct(
        User $expert,
        Subject $canonicalSubject,
        User $assignedBy,
        \DateTimeImmutable $now,
        ?Uuid $id = null,
    ) {
        $utc = UtcInstant::ensure($now);
        $this->id = $id ?? new UuidV7();
        $this->expert = $expert;
        $this->canonicalSubject = $canonicalSubject;
        $this->status = QnaExpertSubjectAssignmentStatus::Active;
        $this->assignedBy = $assignedBy;
        $this->assignedAt = $utc;
        $this->createdAt = $utc;
        $this->updatedAt = $utc;
    }

    /**
     * @internal prefer QnaExpertAssignmentManager
     */
    public static function assign(
        User $expert,
        Subject $canonicalSubject,
        User $assignedBy,
        \DateTimeImmutable $now,
        ?Uuid $id = null,
    ): self {
        return new self($expert, $canonicalSubject, $assignedBy, $now, $id);
    }

    /**
     * @internal prefer QnaExpertAssignmentManager
     */
    public function revoke(User $revokedBy, \DateTimeImmutable $now): void
    {
        if (QnaExpertSubjectAssignmentStatus::Active !== $this->status) {
            throw QnaException::assignmentNotActive();
        }
        $utc = UtcInstant::ensure($now);
        $this->status = QnaExpertSubjectAssignmentStatus::Revoked;
        $this->revokedBy = $revokedBy;
        $this->revokedAt = $utc;
        $this->updatedAt = $utc;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    #[Ignore]
    public function getExpert(): User
    {
        return $this->expert;
    }

    public function getCanonicalSubject(): Subject
    {
        return $this->canonicalSubject;
    }

    public function getStatus(): QnaExpertSubjectAssignmentStatus
    {
        return $this->status;
    }

    #[Ignore]
    public function getAssignedBy(): User
    {
        return $this->assignedBy;
    }

    public function getAssignedAt(): \DateTimeImmutable
    {
        return $this->assignedAt;
    }

    #[Ignore]
    public function getRevokedBy(): ?User
    {
        return $this->revokedBy;
    }

    public function getRevokedAt(): ?\DateTimeImmutable
    {
        return $this->revokedAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
