<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\QuestionReportReason;
use App\Enum\QuestionReportStatus;
use App\Repository\QuestionReportRepository;
use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * A student's report about one question they saw in a finished test.
 *
 * One report per student and question. The question's owner reviews it: the platform
 * team for platform questions, the institution's leadership for institution questions.
 *
 * @internal prefer QuestionReportManager
 */
#[ORM\Entity(repositoryClass: QuestionReportRepository::class)]
#[ORM\Table(name: 'question_reports')]
#[ORM\UniqueConstraint(name: 'uniq_question_report_reporter', columns: ['question_id', 'reporter_id'])]
#[ORM\Index(name: 'idx_question_report_status_created', columns: ['status', 'created_at'])]
#[ORM\Index(name: 'idx_question_report_reporter', columns: ['reporter_id'])]
#[ORM\Index(name: 'idx_question_report_revision', columns: ['question_revision_id'])]
#[ORM\Index(name: 'idx_question_report_closed_by', columns: ['closed_by_id'])]
class QuestionReport
{
    public const NOTE_MAX = 500;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'question_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Question $question;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'question_revision_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private QuestionRevision $questionRevision;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'reporter_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $reporter;

    #[ORM\Column(length: 32, enumType: QuestionReportReason::class)]
    private QuestionReportReason $reason;

    #[ORM\Column(type: Types::STRING, length: self::NOTE_MAX, nullable: true)]
    private ?string $note;

    #[ORM\Column(length: 16, enumType: QuestionReportStatus::class)]
    private QuestionReportStatus $status;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'closed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $closedAt = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'closed_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $closedBy = null;

    private function __construct(QuestionRevision $revision, User $reporter, QuestionReportReason $reason, ?string $note, \DateTimeImmutable $now)
    {
        $this->id = new UuidV7();
        $this->question = $revision->getQuestion();
        $this->questionRevision = $revision;
        $this->reporter = $reporter;
        $this->reason = $reason;
        $this->note = $note;
        $this->status = QuestionReportStatus::Open;
        $this->createdAt = UtcInstant::ensure($now);
    }

    /**
     * @internal prefer QuestionReportManager
     */
    public static function open(QuestionRevision $revision, User $reporter, QuestionReportReason $reason, ?string $note, \DateTimeImmutable $now): self
    {
        return new self($revision, $reporter, $reason, $note, $now);
    }

    /**
     * @internal prefer QuestionReportManager
     */
    public function close(QuestionReportStatus $status, User $actor, \DateTimeImmutable $now): void
    {
        if (QuestionReportStatus::Open === $status) {
            throw new \LogicException('A report closes as resolved or dismissed.');
        }
        $this->status = $status;
        $this->closedBy = $actor;
        $this->closedAt = UtcInstant::ensure($now);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getQuestion(): Question
    {
        return $this->question;
    }

    public function getQuestionRevision(): QuestionRevision
    {
        return $this->questionRevision;
    }

    public function getReporter(): User
    {
        return $this->reporter;
    }

    public function getReason(): QuestionReportReason
    {
        return $this->reason;
    }

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function getStatus(): QuestionReportStatus
    {
        return $this->status;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getClosedAt(): ?\DateTimeImmutable
    {
        return $this->closedAt;
    }
}
