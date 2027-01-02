<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Dto\PublicQnaShowcaseDetail;
use App\Enum\QnaPublicPublicationStatus;
use App\Exception\QnaException;
use App\Http\LenientInt;
use App\Security\AdminPermission;
use App\Service\Admin\AdminNavBuilder;
use App\Service\Admin\AdminPagination;
use App\Service\Admin\AdminQnaPublicationQuery;
use App\Service\Qna\QnaPublicPublicationManager;
use App\Service\Qna\QnaText;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * SuperAdmin-only editorial Q&A showcase preparation, preview, publish, and unpublish workflow.
 */
final class AdminQnaPublicationController extends AdminBaseController
{
    private const ID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';
    private const CSRF_CREATE = 'admin_qna_publication_create';
    private const CSRF_UPDATE_PREFIX = 'admin_qna_publication_update_';
    private const CSRF_PUBLISH_PREFIX = 'admin_qna_publication_publish_';
    private const CSRF_UNPUBLISH_PREFIX = 'admin_qna_publication_unpublish_';

    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly AdminQnaPublicationQuery $publicationQuery,
        private readonly QnaPublicPublicationManager $publicationManager,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('/yonetim/bolum/soru-cevap/vitrin', name: 'app_admin_qna_publications', methods: ['GET'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    #[IsGranted(AdminPermission::ADMIN_QNA_PUBLICATIONS_MANAGE)]
    public function index(Request $request): Response
    {
        $statusParam = trim($request->query->getString('durum'));
        $statusFilter = match ($statusParam) {
            '' => null,
            QnaPublicPublicationStatus::Draft->filterParam() => QnaPublicPublicationStatus::Draft,
            QnaPublicPublicationStatus::Published->filterParam() => QnaPublicPublicationStatus::Published,
            QnaPublicPublicationStatus::Unpublished->filterParam() => QnaPublicPublicationStatus::Unpublished,
            default => throw new NotFoundHttpException('Geçersiz yayın durumu filtresi.'),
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
        $page = $this->publicationQuery->listPage($pageNumber, $statusFilter, $subjectFilter);

        return $this->renderAdmin('admin/qna/publications_index.html.twig', [
            'page' => $page,
            'active_status' => $statusParam,
            'active_subject' => $subjectParam,
            'has_active_filters' => '' !== $statusParam || '' !== $subjectParam,
        ]);
    }

    #[Route('/yonetim/bolum/soru-cevap/vitrin/yeni', name: 'app_admin_qna_publications_new', methods: ['GET'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    #[IsGranted(AdminPermission::ADMIN_QNA_PUBLICATIONS_MANAGE)]
    public function newDraft(Request $request): Response
    {
        $selectedSourceId = trim($request->query->getString('soru'));
        if ('' !== $selectedSourceId) {
            if (!Uuid::isValid($selectedSourceId)) {
                throw new NotFoundHttpException('Kaynak soru bulunamadı.');
            }
            $existingId = $this->publicationQuery->findPublicationIdByQuestion(Uuid::fromString($selectedSourceId));
            if (null !== $existingId) {
                $this->addFlash('warning', 'Bu kaynak soru için zaten bir vitrin kaydı bulunuyor.');
                $redirect = $this->redirectToRoute('app_admin_qna_publications_show', ['id' => $existingId], Response::HTTP_SEE_OTHER);
                $this->applyNoStore($redirect);

                return $redirect;
            }
        }

        // Intentional invariant: visitor editorial inputs always start blank so private original text is never auto-copied.
        return $this->renderNewDraftPage(
            selectedSourceId: $selectedSourceId,
            titleInput: '',
            questionInput: '',
            answerInput: '',
        );
    }

    #[Route('/yonetim/bolum/soru-cevap/vitrin/yeni', name: 'app_admin_qna_publications_create', methods: ['POST'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    #[IsGranted(AdminPermission::ADMIN_QNA_PUBLICATIONS_MANAGE)]
    public function createDraft(Request $request): Response
    {
        if (!$this->isCsrfTokenValid(self::CSRF_CREATE, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('CSRF doğrulaması başarısız.');
        }

        $questionIdRaw = trim($request->request->getString('question_id'));
        $titleInput = $request->request->getString('public_title');
        $questionInput = $request->request->getString('public_question_text');
        $answerInput = $request->request->getString('public_answer_text');

        if (!Uuid::isValid($questionIdRaw)) {
            return $this->renderNewDraftPage(
                selectedSourceId: $questionIdRaw,
                titleInput: $titleInput,
                questionInput: $questionInput,
                answerInput: $answerInput,
                errorMessage: 'Lütfen geçerli bir platform sorusu seçin.',
                statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        try {
            $result = $this->publicationManager->createDraft(
                $this->requireActorId(),
                Uuid::fromString($questionIdRaw),
                $titleInput,
                $questionInput,
                $answerInput,
            );

            $this->addFlash('success', 'Vitrin taslağı oluşturuldu. Önizleyip yayımlayabilirsiniz.');
            $redirect = $this->redirectToRoute('app_admin_qna_publications_show', [
                'id' => $result->publication->getId()->toRfc4122(),
            ], Response::HTTP_SEE_OTHER);
            $this->applyNoStore($redirect);

            return $redirect;
        } catch (QnaException $exception) {
            $reason = $exception->getReason();
            if (QnaException::REASON_UNAUTHORIZED === $reason) {
                throw new AccessDeniedHttpException('Bu işlem için yetkiniz yok.', $exception);
            }
            if (QnaException::REASON_NOT_FOUND === $reason) {
                throw new NotFoundHttpException('Kaynak soru kaydı bulunamadı.', $exception);
            }

            $status = match ($reason) {
                QnaException::REASON_RATE_LIMITED => Response::HTTP_TOO_MANY_REQUESTS,
                QnaException::REASON_PUBLICATION_ALREADY_EXISTS,
                QnaException::REASON_PUBLICATION_CONFLICT,
                QnaException::REASON_CONFLICT => Response::HTTP_CONFLICT,
                default => Response::HTTP_UNPROCESSABLE_ENTITY,
            };

            return $this->renderNewDraftPage(
                selectedSourceId: $questionIdRaw,
                titleInput: $titleInput,
                questionInput: $questionInput,
                answerInput: $answerInput,
                errorMessage: $exception->getMessage(),
                statusCode: $status,
            );
        }
    }

    #[Route('/yonetim/bolum/soru-cevap/vitrin/{id}', name: 'app_admin_qna_publications_show', methods: ['GET'], requirements: ['id' => self::ID], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    #[IsGranted(AdminPermission::ADMIN_QNA_PUBLICATIONS_MANAGE)]
    public function show(string $id): Response
    {
        return $this->renderDetailPage($id);
    }

    #[Route('/yonetim/bolum/soru-cevap/vitrin/{id}/vitrin-gorunumu', name: 'app_admin_qna_publications_preview', methods: ['GET'], requirements: ['id' => self::ID], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    #[IsGranted(AdminPermission::ADMIN_QNA_PUBLICATIONS_MANAGE)]
    public function preview(string $id): Response
    {
        $detail = $this->publicationQuery->detail(Uuid::fromString($id));
        if (null === $detail) {
            throw new NotFoundHttpException('Vitrin yayın kaydı bulunamadı.');
        }

        $showcasePreview = new PublicQnaShowcaseDetail(
            slug: $detail->slug,
            publicTitle: $detail->publicTitle,
            publicQuestionText: $detail->publicQuestionText,
            publicAnswerText: $detail->publicAnswerText,
            subjectName: $detail->source->canonicalSubjectName,
            subjectSlug: '',
            catalogSubjectName: $detail->source->subjectName,
            unitName: $detail->source->unitName,
            topicName: $detail->source->topicName,
            gradeValue: $detail->source->gradeValue,
            publishedAtLocal: $detail->publishedAtLocal ?? 'Önizleme',
        );

        return $this->renderAdmin('admin/qna/publications_preview.html.twig', [
            'detail' => $detail,
            'item' => $showcasePreview,
        ]);
    }

    #[Route('/yonetim/bolum/soru-cevap/vitrin/{id}/guncelle', name: 'app_admin_qna_publications_update', methods: ['POST'], requirements: ['id' => self::ID], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    #[IsGranted(AdminPermission::ADMIN_QNA_PUBLICATIONS_MANAGE)]
    public function update(Request $request, string $id): Response
    {
        if (!$this->isCsrfTokenValid(self::CSRF_UPDATE_PREFIX.$id, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('CSRF doğrulaması başarısız.');
        }

        $titleInput = $request->request->getString('public_title');
        $questionInput = $request->request->getString('public_question_text');
        $answerInput = $request->request->getString('public_answer_text');
        [$expectedVersion, $expectedStatus, $metaError] = $this->parseConcurrencyFields($request);

        if (null !== $metaError) {
            return $this->renderDetailPage(
                id: $id,
                errorMessage: $metaError,
                titleInput: $titleInput,
                questionInput: $questionInput,
                answerInput: $answerInput,
                statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        try {
            $this->publicationManager->updateEditorial(
                $this->requireActorId(),
                Uuid::fromString($id),
                $titleInput,
                $questionInput,
                $answerInput,
                $expectedVersion,
                $expectedStatus,
            );

            $this->addFlash('success', 'Vitrin metinleri güncellendi. Yayın adresi değişmedi.');
            $redirect = $this->redirectToRoute('app_admin_qna_publications_show', ['id' => $id], Response::HTTP_SEE_OTHER);
            $this->applyNoStore($redirect);

            return $redirect;
        } catch (QnaException $exception) {
            return $this->handlePublicationActionException(
                exception: $exception,
                id: $id,
                titleInput: $titleInput,
                questionInput: $questionInput,
                answerInput: $answerInput,
            );
        }
    }

    #[Route('/yonetim/bolum/soru-cevap/vitrin/{id}/yayimla', name: 'app_admin_qna_publications_publish', methods: ['POST'], requirements: ['id' => self::ID], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    #[IsGranted(AdminPermission::ADMIN_QNA_PUBLICATIONS_MANAGE)]
    public function publish(Request $request, string $id): Response
    {
        if (!$this->isCsrfTokenValid(self::CSRF_PUBLISH_PREFIX.$id, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('CSRF doğrulaması başarısız.');
        }

        [$expectedVersion, $expectedStatus, $metaError] = $this->parseConcurrencyFields($request);
        if (null !== $metaError) {
            return $this->renderDetailPage(
                id: $id,
                errorMessage: $metaError,
                statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        try {
            $this->publicationManager->publish(
                $this->requireActorId(),
                Uuid::fromString($id),
                $expectedVersion,
                $expectedStatus,
            );

            $this->addFlash('success', 'Vitrin yayını herkese açık olarak yayımlandı.');
            $redirect = $this->redirectToRoute('app_admin_qna_publications_show', ['id' => $id], Response::HTTP_SEE_OTHER);
            $this->applyNoStore($redirect);

            return $redirect;
        } catch (QnaException $exception) {
            return $this->handlePublicationActionException($exception, $id);
        }
    }

    #[Route('/yonetim/bolum/soru-cevap/vitrin/{id}/kaldir', name: 'app_admin_qna_publications_unpublish', methods: ['POST'], requirements: ['id' => self::ID], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    #[IsGranted(AdminPermission::ADMIN_QNA_PUBLICATIONS_MANAGE)]
    public function unpublish(Request $request, string $id): Response
    {
        if (!$this->isCsrfTokenValid(self::CSRF_UNPUBLISH_PREFIX.$id, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('CSRF doğrulaması başarısız.');
        }

        [$expectedVersion, $expectedStatus, $metaError] = $this->parseConcurrencyFields($request);
        if (null !== $metaError) {
            return $this->renderDetailPage(
                id: $id,
                errorMessage: $metaError,
                statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        try {
            $this->publicationManager->unpublish(
                $this->requireActorId(),
                Uuid::fromString($id),
                $expectedVersion,
                $expectedStatus,
            );

            $this->addFlash('success', 'Vitrin yayını yayından kaldırıldı. Ziyaretçi erişimine kapatıldı.');
            $redirect = $this->redirectToRoute('app_admin_qna_publications_show', ['id' => $id], Response::HTTP_SEE_OTHER);
            $this->applyNoStore($redirect);

            return $redirect;
        } catch (QnaException $exception) {
            return $this->handlePublicationActionException($exception, $id);
        }
    }

    /**
     * @return array{0: int|null, 1: QnaPublicPublicationStatus|null, 2: string|null}
     */
    private function parseConcurrencyFields(Request $request): array
    {
        $expectedVersionRaw = trim($request->request->getString('expected_version'));
        $expectedStatusRaw = trim($request->request->getString('expected_status'));

        if (1 !== preg_match('/^\d+$/', $expectedVersionRaw)) {
            return [null, null, 'Form sürüm bilgisi eksik veya geçersiz; sayfayı yenileyip tekrar deneyin.'];
        }
        $expectedStatus = QnaPublicPublicationStatus::tryFrom($expectedStatusRaw);
        if (null === $expectedStatus) {
            return [null, null, 'Form durum bilgisi eksik veya geçersiz; sayfayı yenileyip tekrar deneyin.'];
        }

        return [(int) $expectedVersionRaw, $expectedStatus, null];
    }

    private function handlePublicationActionException(
        QnaException $exception,
        string $id,
        ?string $titleInput = null,
        ?string $questionInput = null,
        ?string $answerInput = null,
    ): Response {
        $reason = $exception->getReason();
        if (QnaException::REASON_UNAUTHORIZED === $reason) {
            throw new AccessDeniedHttpException('Bu işlem için yetkiniz yok.', $exception);
        }
        if (QnaException::REASON_PUBLICATION_NOT_FOUND === $reason || QnaException::REASON_NOT_FOUND === $reason) {
            throw new NotFoundHttpException('Vitrin yayın kaydı bulunamadı.', $exception);
        }

        $status = match ($reason) {
            QnaException::REASON_RATE_LIMITED => Response::HTTP_TOO_MANY_REQUESTS,
            QnaException::REASON_PUBLICATION_CONFLICT,
            QnaException::REASON_CONFLICT => Response::HTTP_CONFLICT,
            default => Response::HTTP_UNPROCESSABLE_ENTITY,
        };

        $isConflict = QnaException::REASON_PUBLICATION_CONFLICT === $reason || QnaException::REASON_CONFLICT === $reason;

        return $this->renderDetailPage(
            id: $id,
            errorMessage: $exception->getMessage(),
            titleInput: $isConflict ? null : $titleInput,
            questionInput: $isConflict ? null : $questionInput,
            answerInput: $isConflict ? null : $answerInput,
            statusCode: $status,
        );
    }

    private function renderNewDraftPage(
        string $selectedSourceId = '',
        string $titleInput = '',
        string $questionInput = '',
        string $answerInput = '',
        ?string $errorMessage = null,
        int $statusCode = Response::HTTP_OK,
    ): Response {
        $eligibleSources = $this->publicationQuery->listEligibleSources();
        $sourceContext = null;
        if ('' !== $selectedSourceId && Uuid::isValid($selectedSourceId)) {
            $sourceContext = $this->publicationQuery->findSourceContext(Uuid::fromString($selectedSourceId));
        }

        return $this->renderAdmin('admin/qna/publications_new.html.twig', [
            'eligible_sources' => $eligibleSources,
            'selected_source_id' => $selectedSourceId,
            'source_context' => $sourceContext,
            'title_input' => $titleInput,
            'question_input' => $questionInput,
            'answer_input' => $answerInput,
            'error_message' => $errorMessage,
            'csrf_create_id' => self::CSRF_CREATE,
            'title_min' => QnaText::PUBLIC_TITLE_MIN,
            'title_max' => QnaText::PUBLIC_TITLE_MAX,
            'question_min' => QnaText::PUBLIC_QUESTION_MIN,
            'question_max' => QnaText::PUBLIC_QUESTION_MAX,
            'answer_min' => QnaText::PUBLIC_ANSWER_MIN,
            'answer_max' => QnaText::PUBLIC_ANSWER_MAX,
        ], new Response(status: $statusCode));
    }

    private function renderDetailPage(
        string $id,
        ?string $errorMessage = null,
        ?string $titleInput = null,
        ?string $questionInput = null,
        ?string $answerInput = null,
        int $statusCode = Response::HTTP_OK,
    ): Response {
        $detail = $this->publicationQuery->detail(Uuid::fromString($id));
        if (null === $detail) {
            throw new NotFoundHttpException('Vitrin yayın kaydı bulunamadı.');
        }

        return $this->renderAdmin('admin/qna/publications_show.html.twig', [
            'detail' => $detail,
            'error_message' => $errorMessage,
            'title_input' => $titleInput ?? $detail->publicTitle,
            'question_input' => $questionInput ?? $detail->publicQuestionText,
            'answer_input' => $answerInput ?? $detail->publicAnswerText,
            'csrf_update_id' => self::CSRF_UPDATE_PREFIX.$detail->id,
            'csrf_publish_id' => self::CSRF_PUBLISH_PREFIX.$detail->id,
            'csrf_unpublish_id' => self::CSRF_UNPUBLISH_PREFIX.$detail->id,
            'title_min' => QnaText::PUBLIC_TITLE_MIN,
            'title_max' => QnaText::PUBLIC_TITLE_MAX,
            'question_min' => QnaText::PUBLIC_QUESTION_MIN,
            'question_max' => QnaText::PUBLIC_QUESTION_MAX,
            'answer_min' => QnaText::PUBLIC_ANSWER_MIN,
            'answer_max' => QnaText::PUBLIC_ANSWER_MAX,
        ], new Response(status: $statusCode));
    }
}
