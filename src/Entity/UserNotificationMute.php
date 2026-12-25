<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\NotificationType;
use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * M25 bildirim tercihleri: a notification type the user turned off. No row means "on".
 */
#[ORM\Entity]
#[ORM\Table(name: 'user_notification_mutes')]
class UserNotificationMute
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
