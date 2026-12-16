<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\QnaPublicPublicationStatus;
use App\Exception\QnaException;
use App\Repository\QnaPublicPublicationRepository;
use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * Editorial, anonymized public showcase record derived from an eligible platform Q&A question.
 * Keeps editorial fields completely separate from private student/expert texts and keeps URL slug stable.
 *
 * @internal prefer QnaPublicPublicationManager
 */
#[ORM\Entity(repositoryClass: QnaPublicPublicationRepository::class)]
#[ORM\Table(name: 'qna_public_publications')]
#[ORM\UniqueConstraint(name: 'uniq_qna_pub_question', columns: ['question_id'])]
#[ORM\UniqueConstraint(name: 'uniq_qna_pub_slug', columns: ['slug'])]
#[ORM\Index(name: 'idx_qna_pub_status_published', columns: ['status', 'published_at', 'id'])]
#[ORM\Index(name: 'idx_qna_pub_status_updated', columns: ['status', 'updated_at', 'id'])]
#[ORM\Index(name: 'idx_qna_pub_created_by', columns: ['created_by_id'])]
#[ORM\Index(name: 'idx_qna_pub_updated_by', columns: ['updated_by_id'])]
#[ORM\Index(name: 'idx_qna_pub_published_by', columns: ['published_by_id'])]
#[ORM\Index(name: 'idx_qna_pub_unpublished_by', columns: ['unpublished_by_id'])]
class QnaPublicPublication
{
    public const PUBLIC_TITLE_MIN = 5;
    public const PUBLIC_TITLE_MAX = 180;
    public const PUBLIC_QUESTION_MIN = 10;
    public const PUBLIC_QUESTION_MAX = 4000;
    public const PUBLIC_ANSWER_MIN = 10;
    public const PUBLIC_ANSWER_MAX = 10000;
    public const SLUG_MAX = 180;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[Ignore]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'question_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private QnaQuestion $question;

    #[ORM\Column(length: self::SLUG_MAX)]
    private string $slug;

    #[ORM\Column(name: 'public_title', length: self::PUBLIC_TITLE_MAX)]
    private string $publicTitle;

    #[ORM\Column(name: 'public_question_text', type: Types::TEXT, length: 65535)]
    private string $publicQuestionText;

    #[ORM\Column(name: 'public_answer_text', type: Types::TEXT, length: 65535)]
    private string $publicAnswerText;

    #[ORM\Column(length: 32, enumType: QnaPublicPublicationStatus::class)]
    private QnaPublicPublicationStatus $status;

    #[Ignore]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'created_by_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private User $createdBy;

    #[Ignore]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'updated_by_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private User $updatedBy;

    #[Ignore]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'published_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'RESTRICT')]
    private ?User $publishedBy = null;

    #[Ignore]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'unpublished_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'RESTRICT')]
    private ?User $unpublishedBy = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column(name: 'published_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $publishedAt = null;

    #[ORM\Column(name: 'unpublished_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $unpublishedAt = null;

    #[ORM\Column(name: 'version', type: Types::INTEGER, options: ['unsigned' => true, 'default' => 0])]
    private int $version = 0;

    private function __construct(
        QnaQuestion $question,
        User $actor,
        string $slug,
        string $publicTitle,
        string $publicQuestionText,
        string $publicAnswerText,
        \DateTimeImmutable $now,
    ) {
        $utc = UtcInstant::ensure($now);
        $this->id = new UuidV7();
        $this->question = $question;
        $this->slug = $slug;
        $this->publicTitle = $publicTitle;
        $this->publicQuestionText = $publicQuestionText;
        $this->publicAnswerText = $publicAnswerText;
        $this->status = QnaPublicPublicationStatus::Draft;
        $this->createdBy = $actor;
        $this->updatedBy = $actor;
        $this->createdAt = $utc;
        $this->updatedAt = $utc;
    }

    /**
     * @internal prefer QnaPublicPublicationManager
     */
    public static function createDraft(
        QnaQuestion $question,
        User $actor,
        string $slug,
        string $publicTitle,
        string $publicQuestionText,
        string $publicAnswerText,
        \DateTimeImmutable $now,
    ): self {
        return new self(
            $question,
            $actor,
            $slug,
            $publicTitle,
            $publicQuestionText,
            $publicAnswerText,
            $now,
        );
    }

    /**
     * Updates editorial copy only; never mutates URL slug or lifecycle status.
     *
     * @internal prefer QnaPublicPublicationManager
     */
    public function updateEditorial(
        User $actor,
        string $publicTitle,
        string $publicQuestionText,
        string $publicAnswerText,
        \DateTimeImmutable $now,
    ): void {
        $utc = UtcInstant::ensure($now);
        $this->publicTitle = $publicTitle;
        $this->publicQuestionText = $publicQuestionText;
        $this->publicAnswerText = $publicAnswerText;
        $this->updatedBy = $actor;
        $this->updatedAt = $utc;
        ++$this->version;
    }

    /**
     * @internal prefer QnaPublicPublicationManager
     */
    public function publish(User $actor, \DateTimeImmutable $now): void
    {
        if (!$this->status->canPublish()) {
            throw QnaException::invalidPublicationTransition();
        }
        $utc = UtcInstant::ensure($now);
        $this->status = QnaPublicPublicationStatus::Published;
        $this->publishedBy = $actor;
        $this->publishedAt = $utc;
        $this->updatedBy = $actor;
        $this->updatedAt = $utc;
        ++$this->version;
    }

    /**
     * @internal prefer QnaPublicPublicationManager / QnaModerationManager
     */
    public function unpublish(User $actor, \DateTimeImmutable $now): void
    {
        if (!$this->status->canUnpublish()) {
            throw QnaException::invalidPublicationTransition();
        }
        $utc = UtcInstant::ensure($now);
        $this->status = QnaPublicPublicationStatus::Unpublished;
        $this->unpublishedBy = $actor;
        $this->unpublishedAt = $utc;
        $this->updatedBy = $actor;
        $this->updatedAt = $utc;
        ++$this->version;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    #[Ignore]
    public function getQuestion(): QnaQuestion
    {
        return $this->question;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function getPublicTitle(): string
    {
        return $this->publicTitle;
    }

    public function getPublicQuestionText(): string
    {
        return $this->publicQuestionText;
    }

    public function getPublicAnswerText(): string
    {
        return $this->publicAnswerText;
    }

    public function getStatus(): QnaPublicPublicationStatus
    {
        return $this->status;
    }

    #[Ignore]
    public function getCreatedBy(): User
    {
        return $this->createdBy;
    }

    #[Ignore]
    public function getUpdatedBy(): User
    {
        return $this->updatedBy;
    }

    #[Ignore]
    public function getPublishedBy(): ?User
    {
        return $this->publishedBy;
    }

    #[Ignore]
    public function getUnpublishedBy(): ?User
    {
        return $this->unpublishedBy;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getPublishedAt(): ?\DateTimeImmutable
    {
        return $this->publishedAt;
    }

    public function getUnpublishedAt(): ?\DateTimeImmutable
    {
        return $this->unpublishedAt;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    /**
     * Prevent VarDumper / Symfony debug error pages from leaking editorial or user references.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'id' => $this->id->toRfc4122(),
            'slug' => $this->slug,
            'status' => $this->status->value,
            'version' => $this->version,
        ];
    }
}
