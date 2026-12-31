<?php

declare(strict_types=1);

namespace App\Service\Notification;

use App\Entity\UserNotification;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;

final class NotificationTargetResolver
{
    /**
     * Route name => exact required parameter names.
     *
     * @var array<string, list<string>>
     */
    private const ALLOWED = [
        'app_student_homework_show' => ['id'],
        'app_student_qna_show' => ['id'],
        'app_support_show' => ['id'],
        'app_student_announcements' => [],
        'app_teacher_announcements' => [],
        'app_student_notes' => [],
        'app_student_achievements' => [],
        'app_parent_child' => ['reference'],
    ];

    public function __construct(private readonly UrlGeneratorInterface $urls)
    {
    }

    public function resolve(UserNotification $notification): ?string
    {
        $route = $notification->getTargetRoute();
        if (null === $route || !isset(self::ALLOWED[$route])) {
            return null;
        }
        $params = $notification->getTargetParams() ?? [];
        $keys = array_keys($params);
        sort($keys);
        $required = self::ALLOWED[$route];
        sort($required);
        if ($keys !== $required) {
            return null;
        }
        foreach ($params as $value) {
            if (!\is_scalar($value)) {
                return null;
            }
        }
        if ($this->urls instanceof RouterInterface && null === $this->urls->getRouteCollection()->get($route)) {
            return null;
        }

        try {
            return $this->urls->generate($route, $params, UrlGeneratorInterface::ABSOLUTE_PATH);
        } catch (\Throwable) {
            return null;
        }
    }
}
