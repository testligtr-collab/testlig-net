<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Http\LenientInt;
use App\Security\AdminPermission;
use App\Service\Admin\AdminHomeworkOverviewQuery;
use App\Service\Admin\AdminNavBuilder;
use App\Service\Admin\AdminPagination;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * SuperAdmin read-only overview of classroom homework assignments.
 */
final class AdminHomeworkOverviewController extends AdminBaseController
{
    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly AdminHomeworkOverviewQuery $overview,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('/yonetim/bolum/odevler', name: 'app_admin_homework_overview', methods: ['GET'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function index(Request $request): Response
    {
        $total = $this->overview->countAssigned();
        $pageSize = AdminPagination::DEFAULT_PAGE_SIZE;
        $lastPage = max(1, intdiv(max(0, $total - 1), $pageSize) + 1);
        $page = min($lastPage, AdminPagination::normalizePage(LenientInt::get($request->query, 'page', 1)));

        return $this->renderAdmin('admin/homework/index.html.twig', [
            'rows' => $this->overview->listAssigned(AdminPagination::offset($page, $pageSize), $pageSize),
            'total' => $total,
            'page' => $page,
            'last_page' => $lastPage,
        ]);
    }
}
