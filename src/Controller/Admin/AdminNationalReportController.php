<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Report\Bot\PracticeRecommendationPlanner;
use App\Report\National\NationalReportBuilder;
use App\Report\National\NationalReportFilter;
use App\Report\National\NationalReportOptions;
use App\Security\AdminPermission;
use App\Service\Admin\AdminNavBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Türkiye-wide achievement report for Super Admin and Admin: filters, totals,
 * unit → outcome tree, province/district/school ranking, Excel and print page.
 */
#[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
#[IsGranted('ROLE_ADMIN')]
final class AdminNationalReportController extends AdminBaseController
{
    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly NationalReportBuilder $builder,
        private readonly NationalReportOptions $options,
        private readonly PracticeRecommendationPlanner $planner,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('/yonetim/bolum/raporlar/turkiye', name: 'app_admin_national_report', methods: ['GET'], priority: 10)]
    public function index(Request $request): Response
    {
        $filter = NationalReportFilter::fromRequest($request);

        return $this->renderAdmin('admin/reports/national.html.twig', [
            'report' => $this->builder->build($filter, true),
            'filter' => $filter,
            'query' => $filter->toQuery(),
            'choices' => $this->choices($filter),
        ]);
    }

    #[Route('/yonetim/bolum/raporlar/turkiye.xlsx', name: 'app_admin_national_report_xlsx', methods: ['GET'], priority: 10)]
    public function xlsx(Request $request): Response
    {
        $filter = NationalReportFilter::fromRequest($request);

        return $this->builder->xlsxResponse($this->builder->build($filter, true), 'turkiye-geneli-rapor.xlsx');
    }

    #[Route('/yonetim/bolum/raporlar/turkiye/yazdir', name: 'app_admin_national_report_print', methods: ['GET'], priority: 10)]
    public function print(Request $request): Response
    {
        $filter = NationalReportFilter::fromRequest($request);
        $response = $this->render('report/national_print.html.twig', [
            'report' => $this->builder->build($filter, true),
            'title' => 'Türkiye geneli başarı raporu',
            'back_href' => $this->generateUrl('app_admin_national_report', $filter->toQuery()),
        ]);
        $this->applyNoStore($response);

        return $response;
    }

    /**
     * Practice bot preview (step C): who would get which personal set. Nothing is created or sent.
     */
    #[Route('/yonetim/bolum/raporlar/bot-onizleme', name: 'app_admin_practice_bot_preview', methods: ['GET'], priority: 10)]
    public function botPreview(Request $request): Response
    {
        $filter = NationalReportFilter::fromRequest($request);

        return $this->renderAdmin('admin/reports/bot_preview.html.twig', [
            'plan' => $this->planner->plan($filter),
            'query' => $filter->toQuery(),
            'choices' => $this->choices($filter),
        ]);
    }

    /**
     * @return array<string, list<array{value: string, label: string}>>
     */
    private function choices(NationalReportFilter $filter): array
    {
        return [
            'provinces' => $this->options->provinces(),
            'districts' => $this->options->districts($filter->provinceId),
            'schools' => $this->options->schools($filter->districtId),
            'grades' => $this->options->grades(),
            'subjects' => $this->options->subjects($filter->grade),
            'units' => $this->options->units($filter->subjectId, $filter->grade),
            'outcomes' => $this->options->outcomes($filter->unitId),
            'assessments' => $this->options->assessments(),
        ];
    }
}
