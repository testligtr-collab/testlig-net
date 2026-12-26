<?php

declare(strict_types=1);

namespace App\Entity;

use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * M02 misafir denemesi: a free platform test solved without an account. The visitor holds a
 * random token in a cookie; only its SHA-256 is stored. After sign-up the finished run is
 * replayed into a real attempt of the new student ({@see \App\GuestExam\GuestExamClaimer}).
 */
#[ORM\Entity]
#[ORM\Table(name: 'guest_exam_runs')]
#[ORM\Index(name: 'idx_guest_exam_runs_started', columns: ['started_at'])]
class GuestExamRun
{
    public const CLAIM_IMPORTED = 'imported';
    public const CLAIM_SKIPPED = 'skipped';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\Column(name: 'token_hash', length: 64, unique: true)]
    private string $tokenHash;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'assessment_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Assessment $assessment;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'revision_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private AssessmentRevision $revision;

    /** @var array<string, string> question revision id (RFC 4122) => chosen option stable key */
    #[ORM\Column(type: Types::JSON)]
    private array $answers = [];

    #[ORM\Column(name: 'item_count', type: Types::SMALLINT, options: ['unsigned' => true])]
    private int $itemCount;

    #[ORM\Column(name: 'correct_count', type: Types::SMALLINT, nullable: true, options: ['unsigned' => true])]
    private ?int $correctCount = null;

    #[ORM\Column(name: 'started_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $startedAt;

    #[ORM\Column(name: 'finished_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'claimed_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $claimedBy = null;

    #[ORM\Column(name: 'claimed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $claimedAt = null;

    #[ORM\Column(name: 'claim_result', length: 16, nullable: true)]
    private ?string $claimResult = null;

    /** Kodla sınav: the teacher's code this run was started with, and the name the pupil typed. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'access_code_id', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
    private ?ExamAccessCode $accessCode = null;

    #[ORM\Column(name: 'display_name', length: 80, nullable: true)]
    private ?string $displayName = null;

    public function __construct(string $tokenHash, Assessment $assessment, AssessmentRevision $revision, int $itemCount, \DateTimeImmutable $now, ?ExamAccessCode $accessCode = null, ?string $displayName = null)
    {
        $this->id = Uuid::v7();
        $this->accessCode = $accessCode;
        $this->displayName = null === $displayName ? null : mb_substr($displayName, 0, 80);
        $this->tokenHash = $tokenHash;
        $this->assessment = $assessment;
        $this->revision = $revision;
        $this->itemCount = max(0, min($itemCount, 1000));
        $this->startedAt = UtcInstant::ensure($now);
    }

    public function choose(string $questionRevisionId, string $stableKey): void
    {
        if (null !== $this->finishedAt) {
            throw new \LogicException('Finished guest run cannot change.');
        }
        $this->answers[$questionRevisionId] = $stableKey;
    }

    public function finish(int $correctCount, \DateTimeImmutable $now): void
    {
        if (null !== $this->finishedAt) {
            return;
        }
        $this->correctCount = max(0, min($correctCount, $this->itemCount));
        $this->finishedAt = UtcInstant::ensure($now);
    }

    public function markClaimed(User $student, string $result, \DateTimeImmutable $now): void
    {
        $this->claimedBy = $student;
        $this->claimResult = $result;
        $this->claimedAt = UtcInstant::ensure($now);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getAccessCode(): ?ExamAccessCode
    {
        return $this->accessCode;
    }

    public function getDisplayName(): ?string
    {
        return $this->displayName;
    }

    public function getAssessment(): Assessment
    {
        return $this->assessment;
    }

    public function getRevision(): AssessmentRevision
    {
        return $this->revision;
    }

    /**
     * @return array<string, string>
     */
    public function getAnswers(): array
    {
        return $this->answers;
    }

    public function getItemCount(): int
    {
        return $this->itemCount;
    }

    public function getCorrectCount(): ?int
    {
        return $this->correctCount;
    }

    public function getStartedAt(): \DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function getFinishedAt(): ?\DateTimeImmutable
    {
        return $this->finishedAt;
    }

    public function isFinished(): bool
    {
        return null !== $this->finishedAt;
    }

    public function getClaimedBy(): ?User
    {
        return $this->claimedBy;
    }

    public function getClaimResult(): ?string
    {
        return $this->claimResult;
    }
}
