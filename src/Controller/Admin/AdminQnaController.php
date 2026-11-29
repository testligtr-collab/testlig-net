<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\QnaQuestionStatus;
use App\Security\AdminPermission;
use App\Service\Admin\AdminNavBuilder;
use App\Service\Admin\AdminPagination;
use App\Service\Admin\AdminQnaOverviewQuery;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * SuperAdmin-only read-only Q&A status and curriculum context overview.
 * Does not expose student identity, question text, expert answers, or answer actions.
 */
final class AdminQnaController extends AdminBaseController
{
    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly AdminQnaOverviewQuery $overviewQuery,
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
        $page = AdminPagination::normalizePage($request->query->getInt('page', 1));
        $overview = $this->overviewQuery->overview($page, $statusFilter);

        return $this->renderAdmin('admin/qna/index.html.twig', [
            'overview' => $overview,
            'active_filter' => $filterParam,
        ]);
    }
}
