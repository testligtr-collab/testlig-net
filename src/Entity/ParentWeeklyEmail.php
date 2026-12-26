<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * M09 veli haftalık e-postası: a parent who asked for the weekly study report by e-mail.
 * No row = no e-mail. last_week is the Monday (Europe/Istanbul) of the last week sent.
 */
#[ORM\Entity]
#[ORM\Table(name: 'parent_weekly_emails')]
class ParentWeeklyEmail
{
    #[ORM\Id]
    #[ORM\OneToOne]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(name: 'subscribed_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $subscribedAt;

    #[ORM\Column(name: 'last_week', type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastWeek = null;

    public function __construct(User $user, \DateTimeImmutable $now)
    {
        $this->user = $user;
        $this->subscribedAt = $now;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getSubscribedAt(): \DateTimeImmutable
    {
        return $this->subscribedAt;
    }

    public function getLastWeek(): ?\DateTimeImmutable
    {
        return $this->lastWeek;
    }

    public function markSent(\DateTimeImmutable $monday): void
    {
        $this->lastWeek = $monday;
    }
}
