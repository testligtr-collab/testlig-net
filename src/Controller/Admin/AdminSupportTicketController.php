<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\SupportTicketStatus;
use App\Exception\SupportTicketException;
use App\Http\LenientInt;
use App\Repository\SupportTicketRepository;
use App\Security\AdminPermission;
use App\Service\Admin\AdminNavBuilder;
use App\Service\Admin\AdminPagination;
use App\Service\Support\SupportTicketManager;
use App\Service\Support\SupportTicketText;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * SuperAdmin-only support ticket queue, detail, and single reply.
 */
#[Route('/yonetim/bolum/destek')]
final class AdminSupportTicketController extends AdminBaseController
{
    private const CSRF_REPLY_ID = 'admin_support_reply';
    private const CSRF_SPAM_ID = 'admin_support_spam';
    private const CSRF_CLOSE_ID = 'admin_support_close';
    private const ID = '[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}';
    private const FILTERS = ['all', 'awaiting', 'answered', 'closed', 'spam'];

    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly SupportTicketRepository $tickets,
        private readonly SupportTicketManager $manager,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('', name: 'app_admin_support', methods: ['GET'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SUPPORT_MANAGE)]
    public function index(Request $request): Response
    {
        $filter = trim($request->query->getString('status', 'all'));
        if ('' === $filter) {
            $filter = 'all';
        }
        if (!\in_array($filter, self::FILTERS, true)) {
            throw new NotFoundHttpException('Geçersiz durum filtresi.');
        }

        $page = $this->tickets->adminPage(
            'spam' === $filter ? null : SupportTicketStatus::tryFrom($filter),
            AdminPagination::normalizePage(LenientInt::get($request->query, 'page', 1)),
            AdminPagination::DEFAULT_PAGE_SIZE,
            'spam' === $filter,
        );

        return $this->renderAdmin('admin/support/index.html.twig', [
            'page' => $page,
            'counts' => $this->tickets->countByStatus(),
            'active_filter' => $filter,
        ]);
    }

    #[Route('/{id}', name: 'app_admin_support_show', methods: ['GET'], requirements: ['id' => self::ID], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SUPPORT_MANAGE)]
    public function show(string $id): Response
    {
        return $this->renderDetail($id);
    }

    #[Route('/{id}/yanitla', name: 'app_admin_support_reply', methods: ['POST'], requirements: ['id' => self::ID], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SUPPORT_MANAGE)]
    public function reply(Request $request, string $id): Response
    {
        $this->requireCsrfTokenPresent($request->request->all());
        if (!$this->isCsrfTokenValid(self::CSRF_REPLY_ID, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('CSRF doğrulaması başarısız.');
        }

        $replyInput = $request->request->getString('reply_body');
        $expectedVersionRaw = trim($request->request->getString('expected_version'));
        $expectedStatus = SupportTicketStatus::tryFrom(trim($request->request->getString('expected_status')));
        if (1 !== preg_match('/^\d{1,9}$/', $expectedVersionRaw) || SupportTicketStatus::Awaiting !== $expectedStatus) {
            return $this->renderDetail(
                $id,
                SupportTicketException::invalidForm()->getMessage(),
                $replyInput,
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        try {
            $this->manager->reply(
                $this->requireActorId(),
                Uuid::fromString($id),
                (int) $expectedVersionRaw,
                $expectedStatus,
                $replyInput,
            );
        } catch (SupportTicketException $exception) {
            $reason = $exception->getReason();
            if (SupportTicketException::REASON_UNAUTHORIZED === $reason) {
                throw new AccessDeniedHttpException('Bu işlem için yetkiniz yok.', $exception);
            }
            if (SupportTicketException::REASON_NOT_FOUND === $reason) {
                throw new NotFoundHttpException('Destek talebi bulunamadı.', $exception);
            }

            $status = match ($reason) {
                SupportTicketException::REASON_RATE_LIMITED => Response::HTTP_TOO_MANY_REQUESTS,
                SupportTicketException::REASON_CONFLICT, SupportTicketException::REASON_ALREADY_REPLIED => Response::HTTP_CONFLICT,
                default => Response::HTTP_UNPROCESSABLE_ENTITY,
            };
            $stale = Response::HTTP_CONFLICT === $status;

            return $this->renderDetail($id, $exception->getMessage(), $stale ? '' : $replyInput, $status);
        }

        $this->addFlash('success', 'Yanıt kaydedildi. Talep sahibi yanıtı destek taleplerim sayfasında görür.');
        $redirect = $this->redirectToRoute('app_admin_support_show', ['id' => $id], Response::HTTP_SEE_OTHER);
        $this->applyNoStore($redirect);

        return $redirect;
    }

    #[Route('/{id}/spam', name: 'app_admin_support_spam', methods: ['POST'], requirements: ['id' => self::ID], priority: 20)]
    #[IsGranted(AdminPermission::ADMIN_SUPPORT_MANAGE)]
    public function spam(Request $request, string $id): Response
    {
        $this->requireCsrfTokenPresent($request->request->all());
        if (!$this->isCsrfTokenValid(self::CSRF_SPAM_ID, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('CSRF doğrulaması başarısız.');
        }

        $restore = 'restore' === trim($request->request->getString('outcome'));

        return $this->adminAction($request, $id, function (int $version) use ($id, $restore): void {
            if ($restore) {
                $this->manager->restoreFromSpam($this->requireActorId(), Uuid::fromString($id), $version);
                $this->addFlash('success', 'Spam işareti kaldırıldı.');

                return;
            }
            $this->manager->markSpam($this->requireActorId(), Uuid::fromString($id), $version);
            $this->addFlash('success', 'Talep spam olarak işaretlendi.');
        });
    }

    #[Route('/{id}/kapat', name: 'app_admin_support_close', methods: ['POST'], requirements: ['id' => self::ID], priority: 20)]
    #[IsGranted(AdminPermission::ADMIN_SUPPORT_MANAGE)]
    public function close(Request $request, string $id): Response
    {
        $this->requireCsrfTokenPresent($request->request->all());
        if (!$this->isCsrfTokenValid(self::CSRF_CLOSE_ID, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('CSRF doğrulaması başarısız.');
        }

        return $this->adminAction($request, $id, function (int $version) use ($id): void {
            $this->manager->closeByAdmin($this->requireActorId(), Uuid::fromString($id), $version);
            $this->addFlash('success', 'Talep kapatıldı.');
        });
    }

    private function renderDetail(
        string $id,
        ?string $errorMessage = null,
        string $replyInput = '',
        int $statusCode = Response::HTTP_OK,
    ): Response {
        $ticket = $this->tickets->findFreshById(Uuid::fromString($id));
        if (null === $ticket) {
            throw new NotFoundHttpException('Destek talebi bulunamadı.');
        }

        return $this->renderAdmin('admin/support/show.html.twig', [
            'ticket' => $ticket,
            'messages' => $this->tickets->messagesFor($ticket),
            'error_message' => $errorMessage,
            'reply_input' => $replyInput,
            'reply_min' => SupportTicketText::REPLY_MIN,
            'reply_max' => SupportTicketText::REPLY_MAX,
            'csrf_reply_id' => self::CSRF_REPLY_ID,
            'csrf_spam_id' => self::CSRF_SPAM_ID,
            'csrf_close_id' => self::CSRF_CLOSE_ID,
            'queue' => $this->tickets->adminPage(null, 1, AdminPagination::DEFAULT_PAGE_SIZE),
            'counts' => $this->tickets->countByStatus(),
        ], new Response(status: $statusCode));
    }

    /**
     * @param callable(int): void $action
     */
    private function adminAction(Request $request, string $id, callable $action): Response
    {
        $expectedVersionRaw = trim($request->request->getString('expected_version'));
        if (1 !== preg_match('/^\d{1,9}$/', $expectedVersionRaw)) {
            return $this->renderDetail($id, SupportTicketException::invalidForm()->getMessage(), '', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $action((int) $expectedVersionRaw);
        } catch (SupportTicketException $exception) {
            $reason = $exception->getReason();
            if (SupportTicketException::REASON_UNAUTHORIZED === $reason) {
                throw new AccessDeniedHttpException('Bu işlem için yetkiniz yok.', $exception);
            }
            if (SupportTicketException::REASON_NOT_FOUND === $reason) {
                throw new NotFoundHttpException('Destek talebi bulunamadı.', $exception);
            }
            $status = SupportTicketException::REASON_CONFLICT === $reason
                ? Response::HTTP_CONFLICT
                : Response::HTTP_UNPROCESSABLE_ENTITY;

            return $this->renderDetail($id, $exception->getMessage(), '', $status);
        }

        $redirect = $this->redirectToRoute('app_admin_support_show', ['id' => $id], Response::HTTP_SEE_OTHER);
        $this->applyNoStore($redirect);

        return $redirect;
    }
}
