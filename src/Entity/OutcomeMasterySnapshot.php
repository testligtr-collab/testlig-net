<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Görev 84: one student's result per learning outcome, summed over released results and
 * own platform practice. A projection rebuilt by OutcomeMasteryProjector; never edited by hand.
 *
 * Questions without a primary outcome alignment are kept per subject
 * (outcomeKey "u" + subject hex, learningOutcome null) so they are not silently dropped.
 */
#[ORM\Entity]
#[ORM\Table(name: 'outcome_mastery_snapshots')]
#[ORM\Index(name: 'idx_oms_outcome', columns: ['learning_outcome_id'])]
#[ORM\Index(name: 'idx_oms_subject', columns: ['subject_id'])]
class OutcomeMasterySnapshot
{
    #[ORM\Id]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Id]
    #[ORM\Column(name: 'outcome_key', length: 40)]
    private string $outcomeKey;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'subject_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Subject $subject;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'learning_outcome_id', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
    private ?CurriculumLearningOutcome $learningOutcome = null;

    #[ORM\Column(name: 'correct_count')]
    private int $correctCount = 0;

    #[ORM\Column(name: 'total_count')]
    private int $totalCount = 0;

    #[ORM\Column(name: 'awarded_points', type: Types::DECIMAL, precision: 12, scale: 2)]
    private string $awardedPoints = '0.00';

    #[ORM\Column(name: 'maximum_points', type: Types::DECIMAL, precision: 12, scale: 2)]
    private string $maximumPoints = '0.00';

    #[ORM\Column(name: 'last_attempt_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $lastAttemptAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    private function __construct(User $user, string $outcomeKey, Subject $subject)
    {
        $this->user = $user;
        $this->outcomeKey = $outcomeKey;
        $this->subject = $subject;
        $this->lastAttemptAt = new \DateTimeImmutable();
        $this->updatedAt = $this->lastAttemptAt;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getOutcomeKey(): string
    {
        return $this->outcomeKey;
    }

    public function getSubject(): Subject
    {
        return $this->subject;
    }

    public function getLearningOutcome(): ?CurriculumLearningOutcome
    {
        return $this->learningOutcome;
    }

    public function getCorrectCount(): int
    {
        return $this->correctCount;
    }

    public function getTotalCount(): int
    {
        return $this->totalCount;
    }

    public function getAwardedPoints(): string
    {
        return $this->awardedPoints;
    }

    public function getMaximumPoints(): string
    {
        return $this->maximumPoints;
    }

    public function getLastAttemptAt(): \DateTimeImmutable
    {
        return $this->lastAttemptAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
