<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\PrivacyRequestStatus;
use App\Repository\PrivacyRequestRepository;
use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * M33 KVKK: a person asks for their account to be erased. A Super Admin completes it
 * (anonymization) or rejects it with a reason. Data download needs no request: the
 * person downloads it from their account page directly.
 *
 * @internal prefer PrivacyRequestManager
 */
#[ORM\Entity(repositoryClass: PrivacyRequestRepository::class)]
#[ORM\Table(name: 'privacy_requests')]
#[ORM\Index(name: 'idx_privacy_request_status_created', columns: ['status', 'created_at'])]
#[ORM\Index(name: 'idx_privacy_request_user', columns: ['user_id'])]
#[ORM\Index(name: 'idx_privacy_request_closed_by', columns: ['closed_by_id'])]
class PrivacyRequest
{
    public const NOTE_MAX = 500;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(length: 16, enumType: PrivacyRequestStatus::class)]
    private PrivacyRequestStatus $status;

    #[ORM\Column(type: Types::STRING, length: self::NOTE_MAX, nullable: true)]
    private ?string $note;

    #[ORM\Column(name: 'resolution', type: Types::STRING, length: self::NOTE_MAX, nullable: true)]
    private ?string $resolution = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'closed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $closedAt = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'closed_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $closedBy = null;

    private function __construct(User $user, ?string $note, \DateTimeImmutable $now)
    {
        $this->id = new UuidV7();
        $this->user = $user;
        $this->note = $note;
        $this->status = PrivacyRequestStatus::Open;
        $this->createdAt = UtcInstant::ensure($now);
    }

    /**
     * @internal prefer PrivacyRequestManager
     */
    public static function erasure(User $user, ?string $note, \DateTimeImmutable $now): self
    {
        return new self($user, $note, $now);
    }

    /**
     * @internal prefer PrivacyRequestManager
     */
    public function close(PrivacyRequestStatus $status, User $actor, ?string $resolution, \DateTimeImmutable $now): void
    {
        if (PrivacyRequestStatus::Open !== $this->status || PrivacyRequestStatus::Open === $status) {
            throw new \LogicException('Only an open request closes, as completed or rejected.');
        }
        $this->status = $status;
        $this->closedBy = $actor;
        $this->resolution = $resolution;
        $this->closedAt = UtcInstant::ensure($now);
        if (PrivacyRequestStatus::Completed === $status) {
            $this->note = null;
        }
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getStatus(): PrivacyRequestStatus
    {
        return $this->status;
    }

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function getResolution(): ?string
    {
        return $this->resolution;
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
