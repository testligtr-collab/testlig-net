<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\SupportTicketStatus;
use App\Repository\SupportTicketRepository;
use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * User support ticket with at most one inline SuperAdmin reply.
 *
 * The reply is guarded by status + version under PESSIMISTIC_WRITE in SupportTicketManager;
 * UNIQUE(owner_id, request_token) makes a retried create form return the existing ticket.
 *
 * @internal prefer SupportTicketManager
 */
#[ORM\Entity(repositoryClass: SupportTicketRepository::class)]
#[ORM\Table(name: 'support_tickets')]
#[ORM\UniqueConstraint(name: 'uniq_support_ticket_owner_token', columns: ['owner_id', 'request_token'])]
#[ORM\Index(name: 'idx_support_ticket_owner_created', columns: ['owner_id', 'created_at', 'id'])]
#[ORM\Index(name: 'idx_support_ticket_status_created', columns: ['status', 'created_at', 'id'])]
#[ORM\Index(name: 'idx_support_ticket_created', columns: ['created_at', 'id'])]
#[ORM\Index(name: 'idx_support_ticket_replied_by', columns: ['replied_by_id'])]
#[ORM\UniqueConstraint(name: 'uniq_support_ticket_guest_token', columns: ['guest_request_token'])]
#[ORM\Index(name: 'idx_support_ticket_spam_created', columns: ['spam', 'created_at', 'id'])]
#[ORM\Index(name: 'idx_support_ticket_spam_marked_by', columns: ['spam_marked_by_id'])]
class SupportTicket
{
    public const SUBJECT_MIN = 5;
    public const SUBJECT_MAX = 120;
    public const BODY_MIN = 10;
    public const BODY_MAX = 4000;
    public const REPLY_MIN = 10;
    public const REPLY_MAX = 4000;
    public const REQUEST_TOKEN_LENGTH = 36;
    public const GUEST_NAME_MIN = 2;
    public const GUEST_NAME_MAX = 120;
    public const GUEST_EMAIL_MAX = 180;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[Ignore]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'owner_id', referencedColumnName: 'id', nullable: true, onDelete: 'RESTRICT')]
    private ?User $owner;

    #[ORM\Column(name: 'request_token', length: self::REQUEST_TOKEN_LENGTH)]
    private string $requestToken;

    #[ORM\Column(length: self::SUBJECT_MAX)]
    private string $subject;

    #[ORM\Column(type: Types::TEXT, length: 65535)]
    private string $body;

    #[ORM\Column(length: 32, enumType: SupportTicketStatus::class)]
    private SupportTicketStatus $status;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'reply_body', type: Types::TEXT, length: 65535, nullable: true)]
    private ?string $replyBody = null;

    #[Ignore]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'replied_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $repliedBy = null;

    #[ORM\Column(name: 'replied_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $repliedAt = null;

    #[ORM\Column(type: Types::INTEGER, options: ['unsigned' => true, 'default' => 0])]
    private int $version = 0;

    #[ORM\Column(name: 'guest_name', length: self::GUEST_NAME_MAX, nullable: true)]
    private ?string $guestName = null;

    #[ORM\Column(name: 'guest_email', length: self::GUEST_EMAIL_MAX, nullable: true)]
    private ?string $guestEmail = null;

    #[ORM\Column(name: 'guest_request_token', length: self::REQUEST_TOKEN_LENGTH, nullable: true)]
    private ?string $guestRequestToken = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $spam = false;

    #[ORM\Column(name: 'spam_marked_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $spamMarkedAt = null;

    #[Ignore]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'spam_marked_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $spamMarkedBy = null;

    private function __construct(
        ?User $owner,
        string $requestToken,
        string $subject,
        string $body,
        \DateTimeImmutable $now,
        ?string $guestName = null,
        ?string $guestEmail = null,
        ?string $guestRequestToken = null,
    ) {
        $this->id = new UuidV7();
        $this->owner = $owner;
        $this->requestToken = $requestToken;
        $this->subject = $subject;
        $this->body = $body;
        $this->status = SupportTicketStatus::Awaiting;
        $this->createdAt = UtcInstant::ensure($now);
        $this->guestName = $guestName;
        $this->guestEmail = $guestEmail;
        $this->guestRequestToken = $guestRequestToken;
    }

    /**
     * @internal prefer SupportTicketManager
     */
    public static function open(
        User $owner,
        string $requestToken,
        string $subject,
        string $body,
        \DateTimeImmutable $now,
    ): self {
        return new self($owner, $requestToken, $subject, $body, $now);
    }

    /**
     * @internal prefer SupportTicketManager
     */
    public static function openGuest(
        string $guestName,
        string $guestEmail,
        string $requestToken,
        string $subject,
        string $body,
        \DateTimeImmutable $now,
    ): self {
        return new self(null, $requestToken, $subject, $body, $now, $guestName, $guestEmail, $requestToken);
    }

    /**
     * @internal prefer SupportTicketManager; caller must hold PESSIMISTIC_WRITE on this row
     */
    public function recordReply(User $repliedBy, string $replyBody, \DateTimeImmutable $now): void
    {
        if (SupportTicketStatus::Awaiting !== $this->status || null !== $this->replyBody) {
            throw new \LogicException('Support ticket already has a reply.');
        }

        $this->replyBody = $replyBody;
        $this->repliedBy = $repliedBy;
        $this->repliedAt = UtcInstant::ensure($now);
        $this->status = SupportTicketStatus::Answered;
        ++$this->version;
    }

    /**
     * The owner writes again after an answer: the ticket waits for support once more.
     *
     * @internal prefer SupportTicketManager; caller must hold PESSIMISTIC_WRITE on this row
     */
    public function recordFollowUp(): void
    {
        if (SupportTicketStatus::Closed === $this->status) {
            throw new \LogicException('Closed support ticket cannot take messages.');
        }
        $this->status = SupportTicketStatus::Awaiting;
        ++$this->version;
    }

    /**
     * Support answers a follow-up (the first answer stays in reply_body).
     *
     * @internal prefer SupportTicketManager; caller must hold PESSIMISTIC_WRITE on this row
     */
    public function recordStaffMessage(): void
    {
        if (SupportTicketStatus::Awaiting !== $this->status || null === $this->replyBody) {
            throw new \LogicException('Only an answered ticket with a follow-up takes another support message.');
        }
        $this->status = SupportTicketStatus::Answered;
        ++$this->version;
    }

    /**
     * @internal prefer SupportTicketManager; caller must hold PESSIMISTIC_WRITE on this row
     */
    public function close(): void
    {
        if (SupportTicketStatus::Closed === $this->status) {
            return;
        }
        $this->status = SupportTicketStatus::Closed;
        ++$this->version;
    }

    /**
     * @internal prefer SupportTicketManager; caller must hold PESSIMISTIC_WRITE on this row
     */
    public function markSpam(User $actor, \DateTimeImmutable $now): void
    {
        if ($this->spam) {
            return;
        }
        $this->spam = true;
        $this->spamMarkedAt = UtcInstant::ensure($now);
        $this->spamMarkedBy = $actor;
        ++$this->version;
    }

    /**
     * @internal prefer SupportTicketManager; caller must hold PESSIMISTIC_WRITE on this row
     */
    public function restoreFromSpam(): void
    {
        if (!$this->spam) {
            return;
        }
        $this->spam = false;
        $this->spamMarkedAt = null;
        $this->spamMarkedBy = null;
        ++$this->version;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getOwner(): ?User
    {
        return $this->owner;
    }

    public function isGuest(): bool
    {
        return null === $this->owner;
    }

    public function getGuestName(): ?string
    {
        return $this->guestName;
    }

    public function getGuestEmail(): ?string
    {
        return $this->guestEmail;
    }

    public function getContactEmail(): string
    {
        if (null !== $this->owner) {
            return $this->owner->getEmail();
        }

        return (string) $this->guestEmail;
    }

    public function getContactLabel(): string
    {
        if (null !== $this->owner) {
            return $this->owner->getEmail();
        }

        $name = trim((string) $this->guestName);

        return '' !== $name ? $name.' · '.(string) $this->guestEmail : (string) $this->guestEmail;
    }

    public function isSpam(): bool
    {
        return $this->spam;
    }

    public function getSpamMarkedAt(): ?\DateTimeImmutable
    {
        return $this->spamMarkedAt;
    }

    public function getSpamMarkedBy(): ?User
    {
        return $this->spamMarkedBy;
    }

    public function getRequestToken(): string
    {
        return $this->requestToken;
    }

    public function getSubject(): string
    {
        return $this->subject;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function getStatus(): SupportTicketStatus
    {
        return $this->status;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getReplyBody(): ?string
    {
        return $this->replyBody;
    }

    public function getRepliedBy(): ?User
    {
        return $this->repliedBy;
    }

    public function getRepliedAt(): ?\DateTimeImmutable
    {
        return $this->repliedAt;
    }

    public function getVersion(): int
    {
        return $this->version;
    }
}
