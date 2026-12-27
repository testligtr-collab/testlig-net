<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Report\ContentProductionReport;
use App\School\SchoolSpreadsheet;
use App\Security\AdminPermission;
use App\Service\ActiveVerifiedUserPolicy;
use App\Service\Admin\AdminNavBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Per-teacher content production (questions, tests, learning contents) for the payment plan.
 * Super Admin only.
 */
final class AdminContentProductionController extends AdminBaseController
{
    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly ContentProductionReport $report,
        private readonly SchoolSpreadsheet $spreadsheet,
        private readonly ActiveVerifiedUserPolicy $actors,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('/yonetim/icerik-uretimi.{_format}', name: 'app_admin_content_production', methods: ['GET'], requirements: ['_format' => 'html|xlsx'], defaults: ['_format' => 'html'])]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function index(Request $request, string $_format): Response
    {
        if (!$this->actors->isActiveVerifiedSuperAdmin($this->requireActorUser())) {
            throw new AccessDeniedHttpException('Bu rapor yalnız süper admin içindir.');
        }
        [$from, $to, $fromRaw, $toRaw] = $this->range($request);
        $rows = $this->report->rows($from, $to);
        $totals = [];
        foreach (array_keys(ContentProductionReport::COLUMNS) as $metric) {
            $totals[$metric] = array_sum(array_column($rows, $metric));
        }

        if ('xlsx' === $_format) {
            $sheet = [['Öğretmen', 'E-posta', 'Rol', ...array_values(ContentProductionReport::COLUMNS)]];
            foreach ($rows as $row) {
                $line = [(string) $row['name'], (string) $row['email'], (string) $row['role']];
                foreach (array_keys(ContentProductionReport::COLUMNS) as $metric) {
                    $line[] = (string) $row[$metric];
                }
                $sheet[] = $line;
            }
            $sheet[] = ['Toplam', '', '', ...array_map('strval', array_values($totals))];
            $response = new Response($this->spreadsheet->xlsxFromRows($sheet));
            $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, 'icerik-uretimi-'.$fromRaw.'-'.$toRaw.'.xlsx'));
            $this->applyNoStore($response);

            return $response;
        }

        return $this->renderAdmin('admin/content_production.html.twig', [
            'rows' => $rows,
            'columns' => ContentProductionReport::COLUMNS,
            'totals' => $totals,
            'from' => $fromRaw,
            'to' => $toRaw,
            'quick_ranges' => $this->quickRanges($fromRaw, $toRaw),
        ]);
    }

    /**
     * Ready-made ranges for the filter (Istanbul calendar days).
     *
     * @return list<array{label: string, from: string, to: string, active: bool}>
     */
    private function quickRanges(string $fromRaw, string $toRaw): array
    {
        $today = new \DateTimeImmutable('today', new \DateTimeZone('Europe/Istanbul'));
        $ranges = [
            ['Son 7 gün', $today->modify('-6 days'), $today],
            ['Bu ay', $today->modify('first day of this month'), $today->modify('last day of this month')],
            ['Geçen ay', $today->modify('first day of last month'), $today->modify('last day of last month')],
            ['Bu yıl', $today->setDate((int) $today->format('Y'), 1, 1), $today->setDate((int) $today->format('Y'), 12, 31)],
        ];
        $out = [];
        foreach ($ranges as [$label, $from, $to]) {
            $f = $from->format('Y-m-d');
            $t = $to->format('Y-m-d');
            $out[] = ['label' => $label, 'from' => $f, 'to' => $t, 'active' => $f === $fromRaw && $t === $toRaw];
        }

        return $out;
    }

    /**
     * Calendar days in Istanbul; defaults to the current month.
     *
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable, 2: string, 3: string}
     */
    private function range(Request $request): array
    {
        $tz = new \DateTimeZone('Europe/Istanbul');
        $now = new \DateTimeImmutable('now', $tz);
        $parse = static function (string $raw) use ($tz): ?\DateTimeImmutable {
            $d = 1 === preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $raw, $tz) : false;

            return false === $d ? null : $d;
        };
        $from = $parse($request->query->getString('baslangic')) ?? $now->modify('first day of this month')->setTime(0, 0);
        $to = $parse($request->query->getString('bitis')) ?? $now->modify('last day of this month')->setTime(0, 0);
        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }
        $utc = new \DateTimeZone('UTC');

        return [$from->setTimezone($utc), $to->setTime(23, 59, 59)->setTimezone($utc), $from->format('Y-m-d'), $to->format('Y-m-d')];
    }
}
