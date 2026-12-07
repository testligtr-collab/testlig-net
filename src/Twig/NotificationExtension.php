<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\User;
use App\Repository\UserNotificationRepository;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class NotificationExtension extends AbstractExtension
{
    public function __construct(private readonly UserNotificationRepository $notifications)
    {
    }

    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('notification_unread_count', $this->unreadCount(...)),
        ];
    }

    public function unreadCount(User $user): int
    {
        return $this->notifications->countUnread($user);
    }
}
