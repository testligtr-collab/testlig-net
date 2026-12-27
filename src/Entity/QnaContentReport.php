<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\QnaContentReportReason;
use App\Enum\QnaContentReportStatus;
use App\Enum\QnaContentReportTarget;
use App\Repository\QnaContentReportRepository;
use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * A user complaint about a Q&A question or expert answer.
 *
 * One report per reporter, question, and target. SuperAdmin reviews the queue;
 * closing a report does not hide the question by itself.
 *
 * @internal prefer QnaContentReportManager
 */
#[ORM\Entity(repositoryClass: QnaContentReportRepository::class)]
#[ORM\Table(name: 'qna_content_reports')]
#[ORM\UniqueConstraint(name: 'uniq_qna_report_reporter_target', columns: ['reporter_id', 'question_id', 'target'])]
#[ORM\Index(name: 'idx_qna_report_status_created', columns: ['status', 'created_at', 'id'])]
#[ORM\Index(name: 'idx_qna_report_question', columns: ['question_id'])]
#[ORM\Index(name: 'idx_qna_report_answer', columns: ['answer_id'])]
#[ORM\Index(name: 'idx_qna_report_reporter', columns: ['reporter_id'])]
#[ORM\Index(name: 'idx_qna_report_closed_by', columns: ['closed_by_id'])]
class QnaContentReport
{
    public const NOTE_MAX = 500;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'question_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private QnaQuestion $question;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'answer_id', referencedColumnName: 'id', nullable: true, onDelete: 'RESTRICT')]
    private ?QnaAnswer $answer;

    #[Ignore]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'reporter_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private User $reporter;

    #[ORM\Column(length: 16, enumType: QnaContentReportTarget::class)]
    private QnaContentReportTarget $target;

    #[ORM\Column(length: 32, enumType: QnaContentReportReason::class)]
    private QnaContentReportReason $reason;

    #[ORM\Column(type: Types::STRING, length: self::NOTE_MAX, nullable: true)]
    private ?string $note;

    #[ORM\Column(length: 16, enumType: QnaContentReportStatus::class)]
    private QnaContentReportStatus $status;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'closed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $closedAt = null;

    #[Ignore]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'closed_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $closedBy = null;

    private function __construct(
        QnaQuestion $question,
        ?QnaAnswer $answer,
        User $reporter,
        QnaContentReportTarget $target,
        QnaContentReportReason $reason,
        ?string $note,
        \DateTimeImmutable $now,
    ) {
        $this->id = new UuidV7();
        $this->question = $question;
        $this->answer = $answer;
        $this->reporter = $reporter;
        $this->target = $target;
        $this->reason = $reason;
        $this->note = $note;
        $this->status = QnaContentReportStatus::Open;
        $this->createdAt = UtcInstant::ensure($now);
    }

    /**
     * @internal prefer QnaContentReportManager
     */
    public static function open(
        QnaQuestion $question,
        ?QnaAnswer $answer,
        User $reporter,
        QnaContentReportTarget $target,
        QnaContentReportReason $reason,
        ?string $note,
        \DateTimeImmutable $now,
    ): self {
        return new self($question, $answer, $reporter, $target, $reason, $note, $now);
    }

    /**
     * @internal prefer QnaContentReportManager
     */
    public function close(QnaContentReportStatus $status, User $actor, \DateTimeImmutable $now): void
    {
        if (QnaContentReportStatus::Open === $status) {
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

    public function getQuestion(): QnaQuestion
    {
        return $this->question;
    }

    public function getAnswer(): ?QnaAnswer
    {
        return $this->answer;
    }

    public function getReporter(): User
    {
        return $this->reporter;
    }

    public function getTarget(): QnaContentReportTarget
    {
        return $this->target;
    }

    public function getReason(): QnaContentReportReason
    {
        return $this->reason;
    }

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function getStatus(): QnaContentReportStatus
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

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'id' => $this->id->toRfc4122(),
            'target' => $this->target->value,
            'status' => $this->status->value,
        ];
    }
}
