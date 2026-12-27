<?php

declare(strict_types=1);

namespace App\Service\Notification;

use App\Entity\SupportTicket;
use App\Enum\NotificationType;

final class SupportNotificationFanout
{
    public function __construct(private readonly NotificationPublisher $publisher)
    {
    }

    public function afterReply(SupportTicket $ticket): void
    {
        $owner = $ticket->getOwner();
        if (null === $owner) {
            return;
        }

        $this->publisher->deliver(
            $owner,
            NotificationType::SupportReplied,
            'Destek talebin yanıtlandı',
            'Destek talebine bir yanıt eklendi.',
            'support_ticket',
            $ticket->getId(),
            'app_support_show',
            ['id' => $ticket->getId()->toRfc4122()],
            'support_replied:'.$ticket->getId()->toRfc4122().':'.$ticket->getVersion(),
        );
    }
}
