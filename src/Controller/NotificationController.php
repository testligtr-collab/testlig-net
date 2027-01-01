<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Http\LenientInt;
use App\Repository\UserNotificationRepository;
use App\Service\ActiveVerifiedUserPolicy;
use App\Service\Notification\NotificationInbox;
use App\Service\Notification\NotificationTargetResolver;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

#[Route('/bildirimler')]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
final class NotificationController extends AbstractController
{
    private const PAGE_SIZE = 20;
    private const CSRF_MARK_READ = 'notifications_mark_read';
    private const ID = '[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}';

    public function __construct(
        private readonly UserNotificationRepository $notifications,
        private readonly NotificationInbox $inbox,
        private readonly NotificationTargetResolver $targets,
        private readonly ActiveVerifiedUserPolicy $activeUsers,
        private readonly \App\Service\Notification\NotificationPreferences $preferences,
        private readonly \App\Service\Notification\EmailDigest $emailDigest,
        private readonly \App\Parent\ParentWeeklyEmailer $parentWeekly,
    ) {
    }

    #[Route('/ayarlar', name: 'app_notification_settings', methods: ['GET', 'POST'])]
    public function settings(Request $request): Response
    {
        $actor = $this->actor();
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('notification_settings', $request->request->getString('_token'))) {
                throw new AccessDeniedHttpException('CSRF doğrulaması başarısız.');
            }
            $raw = $request->request->all('types');
            $values = array_values(array_filter($raw, 'is_string'));
            $this->preferences->save($actor, $values);
            if ($request->request->has('email_types_present')) {
                $emailRaw = $request->request->all('email_types');
                $emailValues = array_values(array_filter($emailRaw, 'is_string'));
                $this->preferences->saveEmail($actor, $emailValues);
            }
            $this->emailDigest->setSubscribed($actor, '1' === $request->request->getString('email_digest'));
            $this->parentWeekly->setSubscribed($actor, '1' === $request->request->getString('parent_weekly'));
            $this->addFlash('success', 'Bildirim tercihlerin kaydedildi.');

            return $this->noStore($this->redirectToRoute('app_notification_settings', [], Response::HTTP_SEE_OTHER));
        }
        $enabled = $this->preferences->forUser($actor);
        $emailEnabled = $this->preferences->emailForUser($actor);
        $rows = [];
        foreach ($this->preferences->typesFor($actor) as $type) {
            $rows[] = [
                'type' => $type,
                'enabled' => $enabled[$type->value] ?? true,
                'email_enabled' => $emailEnabled[$type->value] ?? true,
            ];
        }

        return $this->noStore($this->render('notification/settings.html.twig', ['rows' => $rows, 'email_digest' => $this->emailDigest->isSubscribed($actor), 'parent_weekly' => $this->parentWeekly->isSubscribed($actor)]));
    }

    /**
     * "Tüm bildirimleri durdur" (Hüseyin, 30.12.2026): one click turns every optional notification
     * off on both channels, plus the daily e-mail summary and the parent weekly report.
     */
    #[Route('/ayarlar/hepsini-durdur', name: 'app_notification_settings_stop_all', methods: ['POST'])]
    public function stopAll(Request $request): Response
    {
        $actor = $this->actor();
        if (!$this->isCsrfTokenValid('notification_stop_all', $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('CSRF doğrulaması başarısız.');
        }
        $this->preferences->save($actor, []);
        $this->preferences->saveEmail($actor, []);
        $this->emailDigest->setSubscribed($actor, false);
        $this->parentWeekly->setSubscribed($actor, false);
        $this->addFlash('success', 'Tüm bildirimler durduruldu. İstediğin zaman buradan yeniden açabilirsin.');

        return $this->noStore($this->redirectToRoute('app_notification_settings', [], Response::HTTP_SEE_OTHER));
    }

    #[Route('', name: 'app_notifications', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $actor = $this->actor();
        $status = trim($request->query->getString('durum'));
        if (!\in_array($status, ['', 'okunmamis'], true)) {
            throw new NotFoundHttpException('Geçersiz bildirim filtresi.');
        }
        $unreadOnly = 'okunmamis' === $status ? true : null;
        $hidden = $this->preferences->mutedInAppValues($actor);
        $total = $this->notifications->countForRecipient($actor, $unreadOnly, $hidden);
        $lastPage = max(1, intdiv(max(0, $total - 1), self::PAGE_SIZE) + 1);
        $page = min($lastPage, max(1, LenientInt::get($request->query, 'page', 1)));
        $rows = [];
        foreach ($this->notifications->listForRecipient(
            $actor,
            $unreadOnly,
            ($page - 1) * self::PAGE_SIZE,
            self::PAGE_SIZE,
            $hidden,
        ) as $notification) {
            $rows[] = [
                'notification' => $notification,
                'target' => $this->targets->resolve($notification),
            ];
        }

        return $this->noStore($this->render('notification/index.html.twig', [
            'rows' => $rows,
            'total' => $total,
            'all_count' => $this->notifications->countForRecipient($actor, null, $hidden),
            'unread_count' => $this->notifications->countUnread($actor, $hidden),
            'active_status' => $status,
            'page' => $page,
            'last_page' => $lastPage,
            'csrf_intent' => self::CSRF_MARK_READ,
        ]));
    }

    #[Route('/tumunu-okundu', name: 'app_notifications_mark_all_read', methods: ['POST'])]
    public function markAllRead(Request $request): Response
    {
        $actor = $this->actor();
        $this->assertCsrf($request);
        $count = $this->inbox->markAllRead($actor);
        $this->addFlash('success', $count > 0 ? \sprintf('%d bildirim okundu olarak işaretlendi.', $count) : 'Okunmamış bildirim yok.');

        return $this->redirectBack($request);
    }

    #[Route('/{id}/okundu', name: 'app_notifications_mark_read', methods: ['POST'], requirements: ['id' => self::ID])]
    public function markRead(string $id, Request $request): Response
    {
        $actor = $this->actor();
        $this->assertCsrf($request);
        try {
            $notificationId = Uuid::fromString($id);
        } catch (\InvalidArgumentException) {
            throw new NotFoundHttpException('Not Found');
        }
        $this->inbox->markRead($actor, $notificationId);

        return $this->redirectBack($request);
    }

    private function actor(): User
    {
        $actor = $this->getUser();
        if (!$actor instanceof User || !$this->activeUsers->isActiveAndVerified($actor)) {
            throw new AccessDeniedHttpException('Bu sayfa için yetkiniz yok.');
        }

        return $actor;
    }

    private function assertCsrf(Request $request): void
    {
        if (!$this->isCsrfTokenValid(self::CSRF_MARK_READ, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('CSRF doğrulaması başarısız.');
        }
    }

    private function redirectBack(Request $request): Response
    {
        $params = [];
        if ('okunmamis' === $request->request->getString('durum')) {
            $params['durum'] = 'okunmamis';
        }
        $page = LenientInt::get($request->request, 'page', 1);
        if ($page > 1) {
            $params['page'] = $page;
        }
        $response = $this->redirectToRoute('app_notifications', $params, Response::HTTP_SEE_OTHER);

        return $this->noStore($response);
    }

    private function noStore(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }
}
