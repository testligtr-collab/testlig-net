<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\NotificationType;
use App\Http\LenientInt;
use App\Repository\UserNotificationRepository;
use App\Security\AdminPermission;
use App\Service\Admin\AdminNavBuilder;
use App\Service\Admin\AdminPagination;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class AdminNotificationsOverviewController extends AdminBaseController
{
    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly UserNotificationRepository $notifications,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('/yonetim/bolum/bildirimler', name: 'app_admin_notifications_overview', methods: ['GET'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function index(Request $request): Response
    {
        $typeValue = trim($request->query->getString('type'));
        $type = '' === $typeValue ? null : NotificationType::tryFrom($typeValue);
        if ('' !== $typeValue && null === $type) {
            throw new NotFoundHttpException('Geçersiz bildirim türü.');
        }

        $readValue = trim($request->query->getString('durum'));
        $readStatus = match ($readValue) {
            '' => null,
            'okundu' => true,
            'okunmamis' => false,
            default => throw new NotFoundHttpException('Geçersiz okundu filtresi.'),
        };
        $fromValue = trim($request->query->getString('from'));
        $toValue = trim($request->query->getString('to'));
        $from = $this->date($fromValue, false);
        $to = $this->date($toValue, true);
        if (null !== $from && null !== $to && $from >= $to) {
            throw new NotFoundHttpException('Geçersiz tarih aralığı.');
        }

        $total = $this->notifications->adminCount($type, $readStatus, $from, $to);
        $pageSize = AdminPagination::DEFAULT_PAGE_SIZE;
        $lastPage = max(1, intdiv(max(0, $total - 1), $pageSize) + 1);
        $page = min($lastPage, AdminPagination::normalizePage(LenientInt::get($request->query, 'page', 1)));

        return $this->renderAdmin('admin/notifications/index.html.twig', [
            'counts' => $this->notifications->adminCounts(),
            'rows' => $this->notifications->adminList(
                $type,
                $readStatus,
                $from,
                $to,
                AdminPagination::offset($page, $pageSize),
                $pageSize,
            ),
            'types' => NotificationType::cases(),
            'filters' => [
                'type' => $typeValue,
                'durum' => $readValue,
                'from' => $fromValue,
                'to' => $toValue,
            ],
            'total' => $total,
            'page' => $page,
            'last_page' => $lastPage,
        ], new Response());
    }

    private function date(string $value, bool $exclusiveEnd): ?\DateTimeImmutable
    {
        if ('' === $value) {
            return null;
        }
        $timezone = new \DateTimeZone('Europe/Istanbul');
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, $timezone);
        $errors = \DateTimeImmutable::getLastErrors();
        if (false === $date || (false !== $errors && (0 !== $errors['warning_count'] || 0 !== $errors['error_count']))
            || $date->format('Y-m-d') !== $value
        ) {
            throw new NotFoundHttpException('Geçersiz tarih filtresi.');
        }
        if ($exclusiveEnd) {
            $date = $date->modify('+1 day');
        }

        return $date->setTimezone(new \DateTimeZone('UTC'));
    }
}
