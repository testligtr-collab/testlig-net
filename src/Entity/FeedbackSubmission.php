<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\FeedbackStatus;
use App\Enum\FeedbackType;
use App\Repository\FeedbackSubmissionRepository;
use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * One-way user feedback (suggestion or issue report) with SuperAdmin moderation: new, reviewed, spam.
 *
 * Kept in feedback_submissions instead of extending SupportTicket: tickets are awaiting/answered with a
 * single reply, feedback has no reply and a soft spam outcome. Separate rows keep ticket queue counts,
 * filters, and ticket meaning untouched.
 *
 * statusBeforeSpam remembers new/reviewed so restoring from spam returns the previous state; the owner
 * always sees that pre-spam status and never the spam mark. Every state change bumps version;
 * FeedbackManager compares it under PESSIMISTIC_WRITE.
 *
 * @internal prefer FeedbackManager
 */
#[ORM\Entity(repositoryClass: FeedbackSubmissionRepository::class)]
#[ORM\Table(name: 'feedback_submissions')]
#[ORM\UniqueConstraint(name: 'uniq_feedback_submission_owner_token', columns: ['owner_id', 'request_token'])]
#[ORM\Index(name: 'idx_feedback_submission_owner_created', columns: ['owner_id', 'created_at', 'id'])]
#[ORM\Index(name: 'idx_feedback_submission_status_created', columns: ['status', 'created_at', 'id'])]
#[ORM\Index(name: 'idx_feedback_submission_reviewed_by', columns: ['reviewed_by_id'])]
class FeedbackSubmission
{
    public const SUBJECT_MIN = 5;
    public const SUBJECT_MAX = 120;
    public const BODY_MIN = 10;
    public const BODY_MAX = 4000;
    public const REQUEST_TOKEN_LENGTH = 36;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[Ignore]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'owner_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private User $owner;

    #[ORM\Column(name: 'request_token', length: self::REQUEST_TOKEN_LENGTH)]
    private string $requestToken;

    #[ORM\Column(length: 32, enumType: FeedbackType::class)]
    private FeedbackType $type;

    #[ORM\Column(length: self::SUBJECT_MAX)]
    private string $subject;

    #[ORM\Column(type: Types::TEXT, length: 65535)]
    private string $body;

    #[ORM\Column(length: 32, enumType: FeedbackStatus::class)]
    private FeedbackStatus $status;

    #[ORM\Column(name: 'status_before_spam', length: 32, nullable: true, enumType: FeedbackStatus::class)]
    private ?FeedbackStatus $statusBeforeSpam = null;

    #[ORM\Column(type: Types::INTEGER, options: ['unsigned' => true, 'default' => 0])]
    private int $version = 0;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'reviewed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $reviewedAt = null;

    #[Ignore]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'reviewed_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $reviewedBy = null;

    #[ORM\Column(name: 'spam_marked_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $spamMarkedAt = null;

    private function __construct(
        User $owner,
        string $requestToken,
        FeedbackType $type,
        string $subject,
        string $body,
        \DateTimeImmutable $now,
    ) {
        $this->id = new UuidV7();
        $this->owner = $owner;
        $this->requestToken = $requestToken;
        $this->type = $type;
        $this->subject = $subject;
        $this->body = $body;
        $this->status = FeedbackStatus::New;
        $this->createdAt = UtcInstant::ensure($now);
    }

    /**
     * @internal prefer FeedbackManager
     */
    public static function open(
        User $owner,
        string $requestToken,
        FeedbackType $type,
        string $subject,
        string $body,
        \DateTimeImmutable $now,
    ): self {
        return new self($owner, $requestToken, $type, $subject, $body, $now);
    }

    /**
     * @internal prefer FeedbackManager; caller must hold PESSIMISTIC_WRITE on this row
     */
    public function markReviewed(User $actor, \DateTimeImmutable $now): void
    {
        if (FeedbackStatus::New !== $this->status) {
            throw new \LogicException('Only new feedback can be marked reviewed.');
        }

        $this->status = FeedbackStatus::Reviewed;
        $this->reviewedAt = UtcInstant::ensure($now);
        $this->reviewedBy = $actor;
        ++$this->version;
    }

    /**
     * @internal prefer FeedbackManager; caller must hold PESSIMISTIC_WRITE on this row
     */
    public function markSpam(\DateTimeImmutable $now): void
    {
        if (FeedbackStatus::Spam === $this->status) {
            throw new \LogicException('Feedback is already marked as spam.');
        }

        $this->statusBeforeSpam = $this->status;
        $this->status = FeedbackStatus::Spam;
        $this->spamMarkedAt = UtcInstant::ensure($now);
        ++$this->version;
    }

    /**
     * @internal prefer FeedbackManager; caller must hold PESSIMISTIC_WRITE on this row
     */
    public function restoreFromSpam(User $actor, \DateTimeImmutable $now): void
    {
        if (FeedbackStatus::Spam !== $this->status) {
            throw new \LogicException('Only spam feedback can be restored.');
        }

        $restore = $this->getRestoreStatus();
        if (FeedbackStatus::Reviewed === $restore && null === $this->reviewedAt) {
            $this->reviewedAt = UtcInstant::ensure($now);
            $this->reviewedBy = $actor;
        }

        $this->status = $restore;
        $this->statusBeforeSpam = null;
        $this->spamMarkedAt = null;
        ++$this->version;
    }

    /**
     * Status a spam entry returns to; a missing or invalid pre-spam value falls back to reviewed.
     */
    public function getRestoreStatus(): FeedbackStatus
    {
        $before = $this->statusBeforeSpam;

        return null === $before || FeedbackStatus::Spam === $before ? FeedbackStatus::Reviewed : $before;
    }

    /**
     * Status shown to the owner: spam is internal, so the owner keeps seeing the pre-spam status.
     */
    public function getUserFacingStatus(): FeedbackStatus
    {
        return FeedbackStatus::Spam === $this->status ? $this->getRestoreStatus() : $this->status;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getOwner(): User
    {
        return $this->owner;
    }

    public function getRequestToken(): string
    {
        return $this->requestToken;
    }

    public function getType(): FeedbackType
    {
        return $this->type;
    }

    public function getSubject(): string
    {
        return $this->subject;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function getStatus(): FeedbackStatus
    {
        return $this->status;
    }

    public function getStatusBeforeSpam(): ?FeedbackStatus
    {
        return $this->statusBeforeSpam;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getReviewedAt(): ?\DateTimeImmutable
    {
        return $this->reviewedAt;
    }

    public function getReviewedBy(): ?User
    {
        return $this->reviewedBy;
    }

    public function getSpamMarkedAt(): ?\DateTimeImmutable
    {
        return $this->spamMarkedAt;
    }
}
