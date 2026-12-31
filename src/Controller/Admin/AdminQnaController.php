<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\QnaQuestionStatus;
use App\Exception\QnaException;
use App\Http\LenientInt;
use App\Security\AdminPermission;
use App\Service\Admin\AdminNavBuilder;
use App\Service\Admin\AdminPagination;
use App\Service\Admin\AdminQnaExpertAssignmentQuery;
use App\Service\Admin\AdminQnaOverviewQuery;
use App\Service\Qna\QnaExpertAssignmentManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * SuperAdmin-only read-only Q&A status/context overview and expert–subject scope management.
 * Does not expose student identity, question text, expert answers, or answer actions.
 */
final class AdminQnaController extends AdminBaseController
{
    private const ID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';
    private const CSRF_ASSIGN = 'admin_qna_expert_assign';
    private const CSRF_REVOKE_PREFIX = 'admin_qna_expert_revoke_';

    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly AdminQnaOverviewQuery $overviewQuery,
        private readonly AdminQnaExpertAssignmentQuery $assignmentQuery,
        private readonly QnaExpertAssignmentManager $assignmentManager,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('/yonetim/bolum/soru-cevap', name: 'app_admin_qna', methods: ['GET'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function index(Request $request): Response
    {
        $filterParam = $request->query->getString('durum');
        $statusFilter = match ($filterParam) {
            'bekleyen' => QnaQuestionStatus::Pending->value,
            'yanitlanan' => QnaQuestionStatus::Answered->value,
            default => null,
        };
        $page = AdminPagination::normalizePage(LenientInt::get($request->query, 'page', 1));
        $overview = $this->overviewQuery->overview($page, $statusFilter);

        return $this->renderAdmin('admin/qna/index.html.twig', [
            'overview' => $overview,
            'active_filter' => $filterParam,
            'can_manage_expert_assignments' => $this->isGranted(AdminPermission::ADMIN_QNA_EXPERT_ASSIGNMENTS_MANAGE),
            'can_moderate_qna' => $this->isGranted(AdminPermission::ADMIN_QNA_MODERATION_MANAGE),
            'can_manage_qna_publications' => $this->isGranted(AdminPermission::ADMIN_QNA_PUBLICATIONS_MANAGE),
        ]);
    }

    #[Route('/yonetim/bolum/soru-cevap/uzman-atamalari', name: 'app_admin_qna_expert_assignments', methods: ['GET'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    #[IsGranted(AdminPermission::ADMIN_QNA_EXPERT_ASSIGNMENTS_MANAGE)]
    public function assignments(): Response
    {
        return $this->renderAssignmentsPage();
    }

    #[Route('/yonetim/bolum/soru-cevap/uzman-atamalari', name: 'app_admin_qna_expert_assign', methods: ['POST'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    #[IsGranted(AdminPermission::ADMIN_QNA_EXPERT_ASSIGNMENTS_MANAGE)]
    public function assign(Request $request): Response
    {
        if (!$this->isCsrfTokenValid(self::CSRF_ASSIGN, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('CSRF doğrulaması başarısız.');
        }

        $expertIdRaw = trim($request->request->getString('expert_id'));
        $subjectIdRaw = trim($request->request->getString('subject_id'));

        if (!Uuid::isValid($expertIdRaw) || !Uuid::isValid($subjectIdRaw)) {
            return $this->renderAssignmentsPage(
                errorMessage: 'Lütfen geçerli bir uzman öğretmen ve platform dersi seçin.',
                selectedExpertId: $expertIdRaw,
                selectedSubjectId: $subjectIdRaw,
                statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        try {
            $result = $this->assignmentManager->assign(
                $this->requireActorId(),
                Uuid::fromString($expertIdRaw),
                Uuid::fromString($subjectIdRaw),
            );
            if ($result->created) {
                $this->addFlash('success', 'Uzman ders ataması kaydedildi.');
            } else {
                $this->addFlash('warning', 'Bu uzman seçilen platform dersine zaten atanmış.');
            }

            $redirect = $this->redirectToRoute('app_admin_qna_expert_assignments', [], Response::HTTP_SEE_OTHER);
            $this->applyNoStore($redirect);

            return $redirect;
        } catch (QnaException $exception) {
            $reason = $exception->getReason();
            if (QnaException::REASON_UNAUTHORIZED === $reason) {
                throw new AccessDeniedHttpException('Bu işlem için yetkiniz yok.', $exception);
            }
            if (QnaException::REASON_ALREADY_ASSIGNED === $reason) {
                $this->addFlash('warning', $exception->getMessage());
                $redirect = $this->redirectToRoute('app_admin_qna_expert_assignments', [], Response::HTTP_SEE_OTHER);
                $this->applyNoStore($redirect);

                return $redirect;
            }
            $status = match ($reason) {
                QnaException::REASON_RATE_LIMITED => Response::HTTP_TOO_MANY_REQUESTS,
                QnaException::REASON_CONFLICT => Response::HTTP_CONFLICT,
                default => Response::HTTP_UNPROCESSABLE_ENTITY,
            };

            return $this->renderAssignmentsPage(
                errorMessage: $exception->getMessage(),
                selectedExpertId: $expertIdRaw,
                selectedSubjectId: $subjectIdRaw,
                statusCode: $status,
            );
        }
    }

    #[Route(
        '/yonetim/bolum/soru-cevap/uzman-atamalari/{id}/kaldir',
        name: 'app_admin_qna_expert_revoke',
        methods: ['POST'],
        requirements: ['id' => self::ID],
        priority: 10,
    )]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    #[IsGranted(AdminPermission::ADMIN_QNA_EXPERT_ASSIGNMENTS_MANAGE)]
    public function revoke(Request $request, string $id): Response
    {
        if (!$this->isCsrfTokenValid(self::CSRF_REVOKE_PREFIX.$id, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('CSRF doğrulaması başarısız.');
        }

        try {
            $revoked = $this->assignmentManager->revoke($this->requireActorId(), Uuid::fromString($id));
            if ($revoked) {
                $this->addFlash('success', 'Uzman ders ataması kaldırıldı. Mevcut soru ve yanıtlar korundu.');
            } else {
                $this->addFlash('warning', 'Bu uzman ders ataması zaten kaldırılmış.');
            }

            $redirect = $this->redirectToRoute('app_admin_qna_expert_assignments', [], Response::HTTP_SEE_OTHER);
            $this->applyNoStore($redirect);

            return $redirect;
        } catch (QnaException $exception) {
            $reason = $exception->getReason();
            if (QnaException::REASON_UNAUTHORIZED === $reason) {
                throw new AccessDeniedHttpException('Bu işlem için yetkiniz yok.', $exception);
            }
            if (QnaException::REASON_ASSIGNMENT_NOT_FOUND === $reason) {
                throw new NotFoundHttpException($exception->getMessage(), $exception);
            }
            $status = match ($reason) {
                QnaException::REASON_RATE_LIMITED => Response::HTTP_TOO_MANY_REQUESTS,
                QnaException::REASON_CONFLICT => Response::HTTP_CONFLICT,
                default => Response::HTTP_UNPROCESSABLE_ENTITY,
            };

            return $this->renderAssignmentsPage(
                errorMessage: $exception->getMessage(),
                statusCode: $status,
            );
        }
    }

    private function renderAssignmentsPage(
        ?string $errorMessage = null,
        string $selectedExpertId = '',
        string $selectedSubjectId = '',
        int $statusCode = Response::HTTP_OK,
    ): Response {
        $page = $this->assignmentQuery->loadPage();

        return $this->renderAdmin('admin/qna/assignments.html.twig', [
            'page' => $page,
            'error_message' => $errorMessage,
            'selected_expert_id' => $selectedExpertId,
            'selected_subject_id' => $selectedSubjectId,
            'csrf_assign_id' => self::CSRF_ASSIGN,
            'csrf_revoke_prefix' => self::CSRF_REVOKE_PREFIX,
        ], new Response(status: $statusCode));
    }
}
