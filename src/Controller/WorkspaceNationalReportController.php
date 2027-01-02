<?php

declare(strict_types=1);

namespace App\Controller;

use App\Controller\Admin\AdminBaseController;
use App\Entity\User;
use App\Report\National\NationalReportBuilder;
use App\Report\National\NationalReportFilter;
use App\Report\National\NationalReportOptions;
use App\Security\AdminAuthorization;
use App\Service\Admin\AdminNavBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Türkiye-wide report for Moderatör, Başöğretmen and Uzman öğretmen (Hüseyin kararı, 29.12.2026):
 * province and district only, no school names or school ranking. Same numbers and privacy as the
 * Super Admin report.
 */
#[IsGranted('ROLE_USER')]
final class WorkspaceNationalReportController extends AdminBaseController
{
    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly NationalReportBuilder $builder,
        private readonly NationalReportOptions $options,
        private readonly AdminAuthorization $adminAuthorization,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('/calisma-alani/raporlar', name: 'app_workspace_national_report', methods: ['GET'])]
    #[Route('/calisma-alani/raporlar.xlsx', name: 'app_workspace_national_report_xlsx', methods: ['GET'], defaults: ['_out' => 'xlsx'])]
    #[Route('/calisma-alani/raporlar/yazdir', name: 'app_workspace_national_report_print', methods: ['GET'], defaults: ['_out' => 'print'])]
    public function index(Request $request, string $_out = 'html'): Response
    {
        $actor = $this->getUser();
        if ((!$this->isGranted('ROLE_MODERATOR') && !$this->isGranted('ROLE_HEAD_TEACHER') && !$this->isGranted('ROLE_EXPERT_TEACHER'))
            || !$actor instanceof User || !$this->adminAuthorization->canViewStaffReports($actor)) {
            throw new AccessDeniedHttpException('Bu sayfaya erişilemiyor.');
        }
        $filter = NationalReportFilter::fromRequest($request, false);
        $report = $this->builder->build($filter, false);
        $query = $filter->toQuery();
        if ('xlsx' === $_out) {
            return $this->builder->xlsxResponse($report, 'turkiye-geneli-rapor.xlsx');
        }
        if ('print' === $_out) {
            $response = $this->render('report/national_print.html.twig', [
                'report' => $report,
                'title' => 'Türkiye geneli başarı raporu',
                'back_href' => $this->generateUrl('app_workspace_national_report', $query),
            ]);
            $this->applyNoStore($response);

            return $response;
        }

        return $this->renderAdmin('workspace/national_report.html.twig', [
            'report' => $report,
            'query' => $query,
            'choices' => [
                'provinces' => $this->options->provinces(),
                'districts' => $this->options->districts($filter->provinceId),
                'grades' => $this->options->grades(),
                'subjects' => $this->options->subjects($filter->grade),
                'units' => $this->options->units($filter->subjectId, $filter->grade),
                'outcomes' => $this->options->outcomes($filter->unitId),
                'assessments' => $this->options->assessments(),
            ],
        ]);
    }
}
