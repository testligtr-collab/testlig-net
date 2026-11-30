<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\GradeLevel;
use App\Enum\QnaQuestionScope;
use App\Enum\QnaQuestionStatus;
use App\Enum\QnaQuestionVisibility;
use App\Exception\QnaException;
use App\Repository\QnaQuestionRepository;
use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * Student platform Q&A question bound to a server-verified CatalogTopic context.
 *
 * @internal prefer QnaQuestionManager / QnaAnswerManager
 */
#[ORM\Entity(repositoryClass: QnaQuestionRepository::class)]
#[ORM\Table(name: 'qna_questions')]
#[ORM\Index(name: 'idx_qna_q_student_created', columns: ['student_id', 'created_at', 'id'])]
#[ORM\Index(name: 'idx_qna_q_scope_status_subj_created', columns: ['scope', 'status', 'canonical_subject_id', 'created_at', 'id'])]
#[ORM\Index(name: 'idx_qna_q_status_created', columns: ['status', 'created_at', 'id'])]
#[ORM\Index(name: 'idx_qna_q_vis_created', columns: ['visibility', 'created_at', 'id'])]
#[ORM\Index(name: 'idx_qna_q_vis_subj_created', columns: ['visibility', 'canonical_subject_id', 'created_at', 'id'])]
#[ORM\Index(name: 'idx_qna_q_canonical_subject', columns: ['canonical_subject_id'])]
#[ORM\Index(name: 'idx_qna_q_topic', columns: ['catalog_topic_id'])]
#[ORM\Index(name: 'idx_qna_q_unit', columns: ['catalog_unit_id'])]
#[ORM\Index(name: 'idx_qna_q_subject', columns: ['catalog_subject_id'])]
#[ORM\Index(name: 'idx_qna_q_moderated_by', columns: ['moderated_by_id'])]
class QnaQuestion
{
    public const QUESTION_MIN = 5;
    public const QUESTION_MAX = 2000;
    public const MODERATION_REASON_MIN = 5;
    public const MODERATION_REASON_MAX = 500;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[Ignore]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'student_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private User $student;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'catalog_topic_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private CatalogTopic $catalogTopic;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'catalog_unit_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private CatalogUnit $catalogUnit;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'catalog_subject_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private CatalogSubject $catalogSubject;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'canonical_subject_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private Subject $canonicalSubject;

    #[ORM\Column(name: 'grade_level', enumType: GradeLevel::class)]
    private GradeLevel $gradeLevel;

    #[ORM\Column(length: 32, enumType: QnaQuestionScope::class)]
    private QnaQuestionScope $scope;

    #[ORM\Column(length: 32, enumType: QnaQuestionStatus::class)]
    private QnaQuestionStatus $status;

    #[ORM\Column(name: 'visibility', length: 32, enumType: QnaQuestionVisibility::class, options: ['default' => 'visible'])]
    private QnaQuestionVisibility $visibility = QnaQuestionVisibility::Visible;

    #[ORM\Column(name: 'moderation_reason', length: self::MODERATION_REASON_MAX, nullable: true)]
    private ?string $moderationReason = null;

    #[Ignore]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'moderated_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'RESTRICT')]
    private ?User $moderatedBy = null;

    #[ORM\Column(name: 'moderated_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $moderatedAt = null;

    #[ORM\Column(name: 'moderation_version', type: Types::INTEGER, options: ['unsigned' => true, 'default' => 0])]
    private int $moderationVersion = 0;

    #[ORM\Column(name: 'question_text', type: Types::TEXT, length: 65535)]
    private string $questionText;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column(name: 'answered_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $answeredAt = null;

    private function __construct(
        User $student,
        CatalogTopic $catalogTopic,
        CatalogUnit $catalogUnit,
        CatalogSubject $catalogSubject,
        Subject $canonicalSubject,
        GradeLevel $gradeLevel,
        QnaQuestionScope $scope,
        string $questionText,
        \DateTimeImmutable $now,
    ) {
        $utc = UtcInstant::ensure($now);
        $this->id = new UuidV7();
        $this->student = $student;
        $this->catalogTopic = $catalogTopic;
        $this->catalogUnit = $catalogUnit;
        $this->catalogSubject = $catalogSubject;
        $this->canonicalSubject = $canonicalSubject;
        $this->gradeLevel = $gradeLevel;
        $this->scope = $scope;
        $this->status = QnaQuestionStatus::Pending;
        $this->questionText = $questionText;
        $this->createdAt = $utc;
        $this->updatedAt = $utc;
    }

    /**
     * @internal prefer QnaQuestionManager
     */
    public static function ask(
        User $student,
        CatalogTopic $catalogTopic,
        CatalogUnit $catalogUnit,
        CatalogSubject $catalogSubject,
        Subject $canonicalSubject,
        GradeLevel $gradeLevel,
        QnaQuestionScope $scope,
        string $questionText,
        \DateTimeImmutable $now,
    ): self {
        return new self(
            $student,
            $catalogTopic,
            $catalogUnit,
            $catalogSubject,
            $canonicalSubject,
            $gradeLevel,
            $scope,
            $questionText,
            $now,
        );
    }

    /**
     * @internal prefer QnaAnswerManager
     */
    public function markAnswered(\DateTimeImmutable $now): void
    {
        if (QnaQuestionStatus::Pending !== $this->status) {
            throw QnaException::alreadyAnswered();
        }
        $utc = UtcInstant::ensure($now);
        $this->status = QnaQuestionStatus::Answered;
        $this->answeredAt = $utc;
        $this->updatedAt = $utc;
    }

    /**
     * @internal prefer QnaModerationManager
     */
    public function hide(User $moderator, string $reason, \DateTimeImmutable $now): bool
    {
        if (QnaQuestionVisibility::Hidden === $this->visibility) {
            return false;
        }
        $utc = UtcInstant::ensure($now);
        $this->visibility = QnaQuestionVisibility::Hidden;
        $this->moderationReason = $reason;
        $this->moderatedBy = $moderator;
        $this->moderatedAt = $utc;
        $this->updatedAt = $utc;
        ++$this->moderationVersion;

        return true;
    }

    /**
     * @internal prefer QnaModerationManager
     */
    public function unhide(User $moderator, string $reason, \DateTimeImmutable $now): bool
    {
        if (QnaQuestionVisibility::Visible === $this->visibility) {
            return false;
        }
        $utc = UtcInstant::ensure($now);
        $this->visibility = QnaQuestionVisibility::Visible;
        $this->moderationReason = $reason;
        $this->moderatedBy = $moderator;
        $this->moderatedAt = $utc;
        $this->updatedAt = $utc;
        ++$this->moderationVersion;

        return true;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getStudent(): User
    {
        return $this->student;
    }

    public function getCatalogTopic(): CatalogTopic
    {
        return $this->catalogTopic;
    }

    public function getCatalogUnit(): CatalogUnit
    {
        return $this->catalogUnit;
    }

    public function getCatalogSubject(): CatalogSubject
    {
        return $this->catalogSubject;
    }

    public function getCanonicalSubject(): Subject
    {
        return $this->canonicalSubject;
    }

    public function getGradeLevel(): GradeLevel
    {
        return $this->gradeLevel;
    }

    public function getScope(): QnaQuestionScope
    {
        return $this->scope;
    }

    public function getStatus(): QnaQuestionStatus
    {
        return $this->status;
    }

    public function getVisibility(): QnaQuestionVisibility
    {
        return $this->visibility;
    }

    public function isVisible(): bool
    {
        return QnaQuestionVisibility::Visible === $this->visibility;
    }

    public function isHidden(): bool
    {
        return QnaQuestionVisibility::Hidden === $this->visibility;
    }

    public function getModerationReason(): ?string
    {
        return $this->moderationReason;
    }

    #[Ignore]
    public function getModeratedBy(): ?User
    {
        return $this->moderatedBy;
    }

    public function getModeratedAt(): ?\DateTimeImmutable
    {
        return $this->moderatedAt;
    }

    public function getModerationVersion(): int
    {
        return $this->moderationVersion;
    }

    public function getQuestionText(): string
    {
        return $this->questionText;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getAnsweredAt(): ?\DateTimeImmutable
    {
        return $this->answeredAt;
    }

    /**
     * Prevent VarDumper / Symfony debug error pages from exposing question or moderation text.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'id' => isset($this->id) ? $this->id->toRfc4122() : null,
            'status' => isset($this->status) ? $this->status->value : null,
            'visibility' => isset($this->visibility) ? $this->visibility->value : null,
            'moderationVersion' => $this->moderationVersion,
        ];
    }
}
