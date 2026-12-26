<?php

declare(strict_types=1);

namespace App\Entity;

use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * M02 kodla sınav: a short code a teacher hands out so a pupil without an account can solve one
 * class assignment. Only the newest unrevoked code of an assignment works.
 */
#[ORM\Entity]
#[ORM\Table(name: 'exam_access_codes')]
#[ORM\Index(name: 'idx_exam_access_codes_delivery', columns: ['delivery_id', 'revoked_at'])]
class ExamAccessCode
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'delivery_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private AssessmentDelivery $delivery;

    #[ORM\Column(length: 16, unique: true)]
    private string $code;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'created_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $createdBy;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'revoked_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $revokedAt = null;

    public function __construct(AssessmentDelivery $delivery, string $code, User $createdBy, \DateTimeImmutable $now)
    {
        $this->id = Uuid::v7();
        $this->delivery = $delivery;
        $this->code = $code;
        $this->createdBy = $createdBy;
        $this->createdAt = UtcInstant::ensure($now);
    }

    public function revoke(\DateTimeImmutable $now): void
    {
        $this->revokedAt ??= UtcInstant::ensure($now);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getDelivery(): AssessmentDelivery
    {
        return $this->delivery;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function isRevoked(): bool
    {
        return null !== $this->revokedAt;
    }
}
