<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\QnaExpertSubjectActiveGuardRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Guarantees at most one active Q&A expert assignment per (expert, canonical_subject).
 *
 * @internal prefer QnaExpertAssignmentManager
 */
#[ORM\Entity(repositoryClass: QnaExpertSubjectActiveGuardRepository::class)]
#[ORM\Table(name: 'qna_expert_subject_active_guards')]
#[ORM\Index(name: 'idx_qna_exp_guard_subject', columns: ['canonical_subject_id'])]
#[ORM\UniqueConstraint(name: 'uniq_qna_exp_guard_assignment', columns: ['assignment_id'])]
class QnaExpertSubjectActiveGuard
{
    #[Ignore]
    #[ORM\Id]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'expert_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private User $expert;

    #[ORM\Id]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'canonical_subject_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private Subject $canonicalSubject;

    #[Ignore]
    #[ORM\OneToOne]
    #[ORM\JoinColumn(name: 'assignment_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private QnaExpertSubjectAssignment $assignment;

    private function __construct(
        User $expert,
        Subject $canonicalSubject,
        QnaExpertSubjectAssignment $assignment,
    ) {
        $this->expert = $expert;
        $this->canonicalSubject = $canonicalSubject;
        $this->assignment = $assignment;
    }

    /**
     * @internal prefer QnaExpertAssignmentManager
     */
    public static function bind(
        User $expert,
        Subject $canonicalSubject,
        QnaExpertSubjectAssignment $assignment,
    ): self {
        return new self($expert, $canonicalSubject, $assignment);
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

    #[Ignore]
    public function getAssignment(): QnaExpertSubjectAssignment
    {
        return $this->assignment;
    }
}
