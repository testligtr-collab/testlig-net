<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\FeedbackStatus;
use App\Exception\FeedbackException;
use App\Http\LenientInt;
use App\Repository\FeedbackSubmissionRepository;
use App\Security\AdminPermission;
use App\Service\Admin\AdminNavBuilder;
use App\Service\Admin\AdminPagination;
use App\Service\Feedback\FeedbackManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * SuperAdmin-only feedback moderation queue under the Destek screen: new / reviewed / spam.
 *
 * Feedback is a separate table from support tickets, so this queue never changes ticket filters or counts.
 * The default view is the "new" review queue; spam only appears under its own filter.
 */
#[Route('/yonetim/bolum/destek/geri-bildirim')]
final class AdminFeedbackController extends AdminBaseController
{
    private const CSRF_TRANSITION_ID = 'admin_feedback_transition';
    private const ID = '[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}';
    private const DEFAULT_FILTER = 'new';
    private const FILTER_ALL = 'all';

    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly FeedbackSubmissionRepository $feedback,
        private readonly FeedbackManager $manager,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('', name: 'app_admin_feedback', methods: ['GET'], priority: 20)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function index(Request $request): Response
    {
        $filter = trim($request->query->getString('status', self::DEFAULT_FILTER));
        if ('' === $filter) {
            $filter = self::DEFAULT_FILTER;
        }
        $status = FeedbackStatus::tryFrom($filter);
        if (null === $status && self::FILTER_ALL !== $filter) {
            throw new NotFoundHttpException('Geçersiz durum filtresi.');
        }

        $page = $this->feedback->adminPage(
            $status,
            AdminPagination::normalizePage(LenientInt::get($request->query, 'page', 1)),
            AdminPagination::DEFAULT_PAGE_SIZE,
        );

        return $this->renderAdmin('admin/feedback/index.html.twig', [
            'page' => $page,
            'counts' => $this->feedback->countByStatus(),
            'active_filter' => $filter,
            'default_filter' => self::DEFAULT_FILTER,
        ]);
    }

    #[Route('/{id}', name: 'app_admin_feedback_show', methods: ['GET'], requirements: ['id' => self::ID], priority: 20)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function show(string $id): Response
    {
        return $this->renderDetail($id);
    }

    #[Route('/{id}/durum', name: 'app_admin_feedback_transition', methods: ['POST'], requirements: ['id' => self::ID], priority: 20)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function transition(Request $request, string $id): Response
    {
        $this->requireCsrfTokenPresent($request->request->all());
        if (!$this->isCsrfTokenValid(self::CSRF_TRANSITION_ID, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('CSRF doğrulaması başarısız.');
        }

        $expectedVersionRaw = trim($request->request->getString('expected_version'));
        $expectedStatus = FeedbackStatus::tryFrom(trim($request->request->getString('expected_status')));
        $targetStatus = FeedbackStatus::tryFrom(trim($request->request->getString('target_status')));
        if (
            1 !== preg_match('/^\d{1,9}$/', $expectedVersionRaw)
            || null === $expectedStatus
            || null === $targetStatus
            || !FeedbackManager::isAllowedPair($expectedStatus, $targetStatus)
        ) {
            return $this->renderDetail($id, FeedbackException::invalidForm()->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $changed = $this->manager->transition(
                $this->requireActorId(),
                Uuid::fromString($id),
                (int) $expectedVersionRaw,
                $expectedStatus,
                $targetStatus,
            );
        } catch (FeedbackException $exception) {
            $reason = $exception->getReason();
            if (FeedbackException::REASON_UNAUTHORIZED === $reason) {
                throw new AccessDeniedHttpException('Bu işlem için yetkiniz yok.', $exception);
            }
            if (FeedbackException::REASON_NOT_FOUND === $reason) {
                throw new NotFoundHttpException('Geri bildirim bulunamadı.', $exception);
            }

            $status = match ($reason) {
                FeedbackException::REASON_RATE_LIMITED => Response::HTTP_TOO_MANY_REQUESTS,
                FeedbackException::REASON_CONFLICT => Response::HTTP_CONFLICT,
                default => Response::HTTP_UNPROCESSABLE_ENTITY,
            };

            return $this->renderDetail($id, $exception->getMessage(), $status);
        }

        $this->addFlash('success', $this->transitionMessage($expectedStatus, $targetStatus, $changed));
        $redirect = $this->redirectToRoute('app_admin_feedback_show', ['id' => $id], Response::HTTP_SEE_OTHER);
        $this->applyNoStore($redirect);

        return $redirect;
    }

    private function transitionMessage(FeedbackStatus $expected, FeedbackStatus $target, bool $changed): string
    {
        if (FeedbackStatus::Spam === $expected) {
            return $changed
                ? 'Spam işareti kaldırıldı; kayıt önceki durumuna ('.$target->adminLabel().') döndü.'
                : 'Geri bildirim zaten spam dışındaydı; değişiklik yapılmadı.';
        }
        if (FeedbackStatus::Spam === $target) {
            return $changed
                ? 'Geri bildirim spam olarak işaretlendi. Gönderen spam işaretini görmez.'
                : 'Geri bildirim zaten spam olarak işaretliydi; değişiklik yapılmadı.';
        }

        return $changed
            ? 'Geri bildirim incelendi olarak işaretlendi.'
            : 'Geri bildirim zaten incelenmişti; değişiklik yapılmadı.';
    }

    private function renderDetail(string $id, ?string $errorMessage = null, int $statusCode = Response::HTTP_OK): Response
    {
        $feedback = $this->feedback->findFreshById(Uuid::fromString($id));
        if (null === $feedback) {
            throw new NotFoundHttpException('Geri bildirim bulunamadı.');
        }

        return $this->renderAdmin('admin/feedback/show.html.twig', [
            'feedback' => $feedback,
            'error_message' => $errorMessage,
            'csrf_transition_id' => self::CSRF_TRANSITION_ID,
        ], new Response(status: $statusCode));
    }
}
