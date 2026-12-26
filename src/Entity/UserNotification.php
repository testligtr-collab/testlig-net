<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\NotificationType;
use App\Repository\UserNotificationRepository;
use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

#[ORM\Entity(repositoryClass: UserNotificationRepository::class)]
#[ORM\Table(name: 'user_notifications')]
#[ORM\UniqueConstraint(name: 'uniq_user_notification_idempotency', columns: ['idempotency_key'])]
#[ORM\Index(name: 'idx_user_notification_recipient_created', columns: ['recipient_id', 'created_at', 'id'])]
#[ORM\Index(name: 'idx_user_notification_recipient_read_created', columns: ['recipient_id', 'read_at', 'created_at', 'id'])]
#[ORM\Index(name: 'idx_user_notification_type_created', columns: ['type', 'created_at', 'id'])]
#[ORM\Index(name: 'idx_user_notification_read_at', columns: ['read_at'])]
class UserNotification
{
    public const TITLE_MAX = 150;
    public const BODY_MAX = 300;
    public const SOURCE_TYPE_MAX = 64;
    public const TARGET_ROUTE_MAX = 120;
    public const IDEMPOTENCY_KEY_MAX = 191;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[Ignore]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'recipient_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private User $recipient;

    #[ORM\Column(length: 32, enumType: NotificationType::class)]
    private NotificationType $type;

    #[ORM\Column(length: self::TITLE_MAX)]
    private string $title;

    #[ORM\Column(length: self::BODY_MAX)]
    private string $body;

    #[ORM\Column(name: 'source_type', length: self::SOURCE_TYPE_MAX)]
    private string $sourceType;

    #[ORM\Column(name: 'source_id', type: UuidType::NAME)]
    private Uuid $sourceId;

    #[ORM\Column(name: 'target_route', length: self::TARGET_ROUTE_MAX, nullable: true)]
    private ?string $targetRoute;

    /**
     * @var array<string, scalar|null>|null
     */
    #[ORM\Column(name: 'target_params', type: Types::JSON, nullable: true)]
    private ?array $targetParams;

    #[ORM\Column(name: 'idempotency_key', length: self::IDEMPOTENCY_KEY_MAX)]
    private string $idempotencyKey;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'read_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $readAt = null;

    /**
     * @param array<string, scalar|null>|null $targetParams
     */
    private function __construct(
        User $recipient,
        NotificationType $type,
        string $title,
        string $body,
        string $sourceType,
        Uuid $sourceId,
        ?string $targetRoute,
        ?array $targetParams,
        string $idempotencyKey,
        \DateTimeImmutable $createdAt,
    ) {
        $this->id = new UuidV7();
        $this->recipient = $recipient;
        $this->type = $type;
        $this->title = $title;
        $this->body = $body;
        $this->sourceType = $sourceType;
        $this->sourceId = $sourceId;
        $this->targetRoute = $targetRoute;
        $this->targetParams = $targetParams;
        $this->idempotencyKey = $idempotencyKey;
        $this->createdAt = UtcInstant::ensure($createdAt);
    }

    /**
     * @param array<string, scalar|null>|null $targetParams
     */
    public static function create(
        User $recipient,
        NotificationType $type,
        string $title,
        string $body,
        string $sourceType,
        Uuid $sourceId,
        ?string $targetRoute,
        ?array $targetParams,
        string $idempotencyKey,
        \DateTimeImmutable $createdAt,
    ): self {
        return new self(
            $recipient,
            $type,
            $title,
            $body,
            $sourceType,
            $sourceId,
            $targetRoute,
            $targetParams,
            $idempotencyKey,
            $createdAt,
        );
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    #[Ignore]
    public function getRecipient(): User
    {
        return $this->recipient;
    }

    public function getType(): NotificationType
    {
        return $this->type;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function getSourceType(): string
    {
        return $this->sourceType;
    }

    public function getSourceId(): Uuid
    {
        return $this->sourceId;
    }

    public function getTargetRoute(): ?string
    {
        return $this->targetRoute;
    }

    /**
     * @return array<string, scalar|null>|null
     */
    public function getTargetParams(): ?array
    {
        return $this->targetParams;
    }

    public function getIdempotencyKey(): string
    {
        return $this->idempotencyKey;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return UtcInstant::ensure($this->createdAt);
    }

    public function getReadAt(): ?\DateTimeImmutable
    {
        return null === $this->readAt ? null : UtcInstant::ensure($this->readAt);
    }

    public function markRead(\DateTimeImmutable $at): void
    {
        if (null === $this->readAt) {
            $this->readAt = UtcInstant::ensure($at);
        }
    }

    public function isRead(): bool
    {
        return null !== $this->readAt;
    }
}
