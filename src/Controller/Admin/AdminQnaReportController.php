<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\QnaContentReportStatus;
use App\Exception\QnaException;
use App\Repository\QnaContentReportRepository;
use App\Security\AdminPermission;
use App\Service\Admin\AdminNavBuilder;
use App\Service\Qna\QnaContentReportManager;
use App\Service\Qna\QnaText;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * SuperAdmin queue for Q&A content complaints.
 */
final class AdminQnaReportController extends AdminBaseController
{
    private const ID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';
    private const CSRF_PREFIX = 'admin_qna_report_close_';

    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly QnaContentReportRepository $reports,
        private readonly QnaContentReportManager $reportManager,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('/yonetim/bolum/soru-cevap/moderasyon/bildirimler', name: 'app_admin_qna_reports', methods: ['GET'], priority: 20)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    #[IsGranted(AdminPermission::ADMIN_QNA_MODERATION_MANAGE)]
    public function index(Request $request): Response
    {
        $statusParam = trim($request->query->getString('durum'));
        $status = match ($statusParam) {
            '', 'acik' => QnaContentReportStatus::Open,
            'islem' => QnaContentReportStatus::Resolved,
            'yersiz' => QnaContentReportStatus::Dismissed,
            'tumu' => null,
            default => throw new NotFoundHttpException('Geçersiz durum filtresi.'),
        };

        $rows = [];
        foreach ($this->reports->listByStatus($status) as $report) {
            $rows[] = [
                'id' => $report->getId()->toRfc4122(),
                'question_id' => $report->getQuestion()->getId()->toRfc4122(),
                'target_label' => $report->getTarget()->label(),
                'reason_label' => $report->getReason()->label(),
                'note' => $report->getNote(),
                'status' => $report->getStatus(),
                'status_label' => $report->getStatus()->label(),
                'created_at_local' => QnaText::formatIstanbul($report->getCreatedAt()),
                'open' => QnaContentReportStatus::Open === $report->getStatus(),
                'csrf_id' => self::CSRF_PREFIX.$report->getId()->toRfc4122(),
            ];
        }

        return $this->renderAdmin('admin/qna/reports.html.twig', [
            'rows' => $rows,
            'open_count' => $this->reports->countOpen(),
            'active_status' => '' === $statusParam ? 'acik' : $statusParam,
        ]);
    }

    #[Route('/yonetim/bolum/soru-cevap/moderasyon/bildirimler/{id}/kapat', name: 'app_admin_qna_report_close', methods: ['POST'], requirements: ['id' => self::ID], priority: 20)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    #[IsGranted(AdminPermission::ADMIN_QNA_MODERATION_MANAGE)]
    public function close(Request $request, string $id): Response
    {
        if (!$this->isCsrfTokenValid(self::CSRF_PREFIX.$id, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('CSRF doğrulaması başarısız.');
        }

        try {
            $this->reportManager->close(
                $this->requireActorUser(),
                Uuid::fromString($id),
                $request->request->getString('outcome'),
            );
            $this->addFlash('success', 'Bildirim kapatıldı. Soru görünürlüğü değişmedi.');
        } catch (QnaException $exception) {
            if (QnaException::REASON_UNAUTHORIZED === $exception->getReason()) {
                throw new AccessDeniedHttpException('Bu işlem için yetkiniz yok.', $exception);
            }
            if (QnaException::REASON_REPORT_NOT_FOUND === $exception->getReason()) {
                throw new NotFoundHttpException('Bildirim kaydı bulunamadı.', $exception);
            }
            $this->addFlash('error', $exception->getMessage());
        }

        $redirect = $this->redirectToRoute('app_admin_qna_reports', [], Response::HTTP_SEE_OTHER);
        $this->applyNoStore($redirect);

        return $redirect;
    }
}
