<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\NotificationType;
use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * M25: a notification type the user does not want in the daily e-mail summary. No row means "on".
 */
#[ORM\Entity]
#[ORM\Table(name: 'user_notification_email_mutes')]
class UserNotificationEmailMute
{
    #[ORM\Id]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Id]
    #[ORM\Column(name: 'type', length: 40, enumType: NotificationType::class)]
    private NotificationType $type;

    #[ORM\Column(name: 'muted_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $mutedAt;

    public function __construct(User $user, NotificationType $type, \DateTimeImmutable $now)
    {
        $this->user = $user;
        $this->type = $type;
        $this->mutedAt = UtcInstant::ensure($now);
    }

    public function getType(): NotificationType
    {
        return $this->type;
    }
}
