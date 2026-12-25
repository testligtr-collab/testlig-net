<?php

declare(strict_types=1);

namespace App\Entity;

use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * M25 e-posta bildirimi: a user who asked for a daily e-mail summary. No row = no e-mail.
 */
#[ORM\Entity]
#[ORM\Table(name: 'user_email_digests')]
class UserEmailDigest
{
    #[ORM\Id]
    #[ORM\OneToOne]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(name: 'subscribed_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $subscribedAt;

    #[ORM\Column(name: 'last_sent_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastSentAt = null;

    public function __construct(User $user, \DateTimeImmutable $now)
    {
        $this->user = $user;
        $this->subscribedAt = UtcInstant::ensure($now);
    }

    public function markSent(\DateTimeImmutable $now): void
    {
        $this->lastSentAt = UtcInstant::ensure($now);
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getSubscribedAt(): \DateTimeImmutable
    {
        return $this->subscribedAt;
    }

    public function getLastSentAt(): ?\DateTimeImmutable
    {
        return $this->lastSentAt;
    }
}
