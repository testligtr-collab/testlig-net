<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\QnaQuestionVisibility;
use App\Exception\QnaException;
use App\Http\LenientInt;
use App\Security\AdminPermission;
use App\Service\Admin\AdminNavBuilder;
use App\Service\Admin\AdminPagination;
use App\Service\Admin\AdminQnaModerationQuery;
use App\Service\Qna\QnaModerationManager;
use App\Service\Qna\QnaText;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * SuperAdmin-only Q&A moderation list, detail, hide, and unhide workflow.
 */
final class AdminQnaModerationController extends AdminBaseController
{
    private const ID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';
    private const CSRF_HIDE_PREFIX = 'admin_qna_mod_hide_';
    private const CSRF_UNHIDE_PREFIX = 'admin_qna_mod_unhide_';

    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly AdminQnaModerationQuery $moderationQuery,
        private readonly QnaModerationManager $moderationManager,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('/yonetim/bolum/soru-cevap/moderasyon', name: 'app_admin_qna_moderation', methods: ['GET'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    #[IsGranted(AdminPermission::ADMIN_QNA_MODERATION_MANAGE)]
    public function index(Request $request): Response
    {
        $visibilityParam = trim($request->query->getString('gorunurluk'));
        $visibilityFilter = match ($visibilityParam) {
            '' => null,
            QnaQuestionVisibility::Visible->filterParam() => QnaQuestionVisibility::Visible,
            QnaQuestionVisibility::Hidden->filterParam() => QnaQuestionVisibility::Hidden,
            default => throw new NotFoundHttpException('Geçersiz görünürlük filtresi.'),
        };

        $subjectParam = trim($request->query->getString('ders'));
        $subjectFilter = null;
        if ('' !== $subjectParam) {
            if (!Uuid::isValid($subjectParam)) {
                throw new NotFoundHttpException('Geçersiz ders filtresi.');
            }
            $subjectFilter = Uuid::fromString($subjectParam);
        }

        $pageNumber = AdminPagination::normalizePage(LenientInt::get($request->query, 'page', 1));
        $page = $this->moderationQuery->listPage($pageNumber, $visibilityFilter, $subjectFilter);

        $selectedId = trim($request->query->getString('soru'));
        $selectedOnPage = false;
        foreach ($page->rows as $row) {
            if ($row->id === $selectedId) {
                $selectedOnPage = true;
                break;
            }
        }
        if (!$selectedOnPage) {
            $selectedId = $page->rows[0]->id ?? '';
        }
        $selectedDetail = '' !== $selectedId && Uuid::isValid($selectedId)
            ? $this->moderationQuery->detail(Uuid::fromString($selectedId))
            : null;

        return $this->renderAdmin('admin/qna/moderation_index.html.twig', [
            'page' => $page,
            'active_visibility' => $visibilityParam,
            'active_subject' => $subjectParam,
            'has_active_filters' => '' !== $visibilityParam || '' !== $subjectParam,
            'detail' => $selectedDetail,
            'selected_id' => $selectedDetail?->id,
            'error_message' => null,
            'reason_input' => '',
            'reason_min' => QnaText::MODERATION_REASON_MIN,
            'reason_max' => QnaText::MODERATION_REASON_MAX,
            'csrf_hide_id' => null !== $selectedDetail ? self::CSRF_HIDE_PREFIX.$selectedDetail->id : '',
            'csrf_unhide_id' => null !== $selectedDetail ? self::CSRF_UNHIDE_PREFIX.$selectedDetail->id : '',
        ]);
    }

    #[Route('/yonetim/bolum/soru-cevap/moderasyon/{id}', name: 'app_admin_qna_moderation_show', methods: ['GET'], requirements: ['id' => self::ID], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    #[IsGranted(AdminPermission::ADMIN_QNA_MODERATION_MANAGE)]
    public function show(string $id): Response
    {
        return $this->renderDetailPage($id);
    }

    #[Route('/yonetim/bolum/soru-cevap/moderasyon/{id}/gizle', name: 'app_admin_qna_moderation_hide', methods: ['POST'], requirements: ['id' => self::ID], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    #[IsGranted(AdminPermission::ADMIN_QNA_MODERATION_MANAGE)]
    public function hide(Request $request, string $id): Response
    {
        return $this->handleModerationPost($request, $id, hide: true);
    }

    #[Route('/yonetim/bolum/soru-cevap/moderasyon/{id}/geri-ac', name: 'app_admin_qna_moderation_unhide', methods: ['POST'], requirements: ['id' => self::ID], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    #[IsGranted(AdminPermission::ADMIN_QNA_MODERATION_MANAGE)]
    public function unhide(Request $request, string $id): Response
    {
        return $this->handleModerationPost($request, $id, hide: false);
    }

    private function handleModerationPost(Request $request, string $id, bool $hide): Response
    {
        $csrfId = ($hide ? self::CSRF_HIDE_PREFIX : self::CSRF_UNHIDE_PREFIX).$id;
        if (!$this->isCsrfTokenValid($csrfId, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('CSRF doğrulaması başarısız.');
        }

        $reasonInput = $request->request->getString('moderation_reason');
        $expectedVersionRaw = trim($request->request->getString('expected_version'));
        $expectedVisibilityRaw = trim($request->request->getString('expected_visibility'));

        if (1 !== preg_match('/^\d+$/', $expectedVersionRaw)) {
            return $this->renderDetailPage(
                id: $id,
                errorMessage: 'Form sürüm bilgisi eksik veya geçersiz; sayfayı yenileyip tekrar deneyin.',
                reasonInput: $reasonInput,
                statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }
        $expectedVersion = (int) $expectedVersionRaw;

        $expectedVisibility = QnaQuestionVisibility::tryFrom($expectedVisibilityRaw);
        if (null === $expectedVisibility) {
            return $this->renderDetailPage(
                id: $id,
                errorMessage: 'Form durum bilgisi eksik veya geçersiz; sayfayı yenileyip tekrar deneyin.',
                reasonInput: $reasonInput,
                statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $questionId = Uuid::fromString($id);

        try {
            $result = $hide
                ? $this->moderationManager->hide(
                    $this->requireActorId(),
                    $questionId,
                    $reasonInput,
                    $expectedVersion,
                    $expectedVisibility,
                )
                : $this->moderationManager->unhide(
                    $this->requireActorId(),
                    $questionId,
                    $reasonInput,
                    $expectedVersion,
                    $expectedVisibility,
                );

            if ($result->changed) {
                $this->addFlash(
                    'success',
                    $hide
                        ? 'Soru moderasyonla gizlendi. Uzman kuyruğu ve öğrenci görünümü güncellendi.'
                        : 'Soru moderasyondan geri açıldı.',
                );
            } else {
                $this->addFlash(
                    'warning',
                    $hide ? 'Bu soru zaten gizli durumda.' : 'Bu soru zaten görünür durumda.',
                );
            }

            $redirect = $this->redirectToRoute('app_admin_qna_moderation_show', ['id' => $id], Response::HTTP_SEE_OTHER);
            $this->applyNoStore($redirect);

            return $redirect;
        } catch (QnaException $exception) {
            $reason = $exception->getReason();
            if (QnaException::REASON_UNAUTHORIZED === $reason) {
                throw new AccessDeniedHttpException('Bu işlem için yetkiniz yok.', $exception);
            }
            if (QnaException::REASON_NOT_FOUND === $reason) {
                throw new NotFoundHttpException('Soru kaydı bulunamadı.', $exception);
            }

            $status = match ($reason) {
                QnaException::REASON_RATE_LIMITED => Response::HTTP_TOO_MANY_REQUESTS,
                QnaException::REASON_CONFLICT => Response::HTTP_CONFLICT,
                default => Response::HTTP_UNPROCESSABLE_ENTITY,
            };

            return $this->renderDetailPage(
                id: $id,
                errorMessage: $exception->getMessage(),
                reasonInput: QnaException::REASON_CONFLICT === $reason ? '' : $reasonInput,
                statusCode: $status,
            );
        }
    }

    private function renderDetailPage(
        string $id,
        ?string $errorMessage = null,
        string $reasonInput = '',
        int $statusCode = Response::HTTP_OK,
    ): Response {
        $detail = $this->moderationQuery->detail(Uuid::fromString($id));
        if (null === $detail) {
            throw new NotFoundHttpException('Soru kaydı bulunamadı.');
        }

        return $this->renderAdmin('admin/qna/moderation_show.html.twig', [
            'detail' => $detail,
            'page' => $this->moderationQuery->listPage(1, null, null),
            'selected_id' => $detail->id,
            'active_visibility' => '',
            'active_subject' => '',
            'has_active_filters' => false,
            'error_message' => $errorMessage,
            'reason_input' => $reasonInput,
            'reason_min' => QnaText::MODERATION_REASON_MIN,
            'reason_max' => QnaText::MODERATION_REASON_MAX,
            'csrf_hide_id' => self::CSRF_HIDE_PREFIX.$detail->id,
            'csrf_unhide_id' => self::CSRF_UNHIDE_PREFIX.$detail->id,
        ], new Response(status: $statusCode));
    }
}
