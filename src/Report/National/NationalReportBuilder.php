<?php

declare(strict_types=1);

namespace App\Report\National;

use App\School\SchoolSpreadsheet;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * Puts the report together for the screen, the print page and the Excel file, so all three show the same numbers.
 */
final class NationalReportBuilder
{
    public function __construct(
        private readonly NationalReportQuery $query,
        private readonly NationalReportOptions $options,
        private readonly SchoolSpreadsheet $spreadsheet,
    ) {
    }

    /**
     * @param bool $allowSchools false: province and district only, no school names
     *
     * @return array<string, mixed>
     */
    public function build(NationalReportFilter $filter, bool $allowSchools): array
    {
        $level = 'province';
        if (null !== $filter->districtId) {
            $level = $allowSchools ? 'school' : 'district';
        } elseif (null !== $filter->provinceId) {
            $level = 'district';
        }
        $summary = $this->query->summary($filter);
        $baseline = $filter->hasLocation() ? $this->query->summary($filter->withoutLocation()) : null;

        return [
            'summary' => $summary,
            'baseline' => $baseline,
            'tree' => $this->query->unitTree($filter),
            'ranking_level' => $level,
            'ranking' => null !== $filter->schoolId ? [] : $this->query->ranking($filter, $level),
            'weak' => $this->query->weakOutcomes($filter),
            'min_students' => $this->query->minStudents(),
            'min_items' => NationalReportQuery::MIN_ITEMS,
            'filter_labels' => $this->labels($filter),
        ];
    }

    /**
     * Report for one institution (kurum) or for a teacher's own classrooms. The comparison line is the
     * Türkiye average for the same subject/unit/outcome/test filters. One student chosen: no privacy
     * threshold, since the viewer already sees that student's results.
     *
     * @param array<string, string> $classroomNames classroom id hex → name, for the classroom comparison
     *
     * @return array<string, mixed>
     */
    public function buildScoped(NationalReportFilter $filter, NationalReportScope $scope, array $classroomNames, bool $withStudents, string $scopeLabel): array
    {
        $query = null !== $scope->studentUserId ? $this->query->withMinStudents(1) : $this->query;
        $national = $this->query->summary($filter->withoutLocation());

        return [
            'summary' => $query->summary($filter, $scope),
            'baseline' => $national,
            'baseline_label' => 'Türkiye ort.',
            'tree' => $query->unitTree($filter, $scope),
            'ranking_level' => 'classroom',
            'ranking' => null === $scope->studentUserId && \count($classroomNames) > 1 ? $query->byClassroom($filter, $scope, $classroomNames) : [],
            'students' => $withStudents && null === $scope->studentUserId ? $query->byStudent($filter, $scope) : [],
            'weak' => $query->weakOutcomes($filter, 5, $scope),
            'min_students' => $query->minStudents(),
            'min_items' => NationalReportQuery::MIN_ITEMS,
            'filter_labels' => array_values(array_filter(array_merge([$scopeLabel], \array_slice($this->labels($filter), 1)))),
        ];
    }

    /**
     * @param array<string, mixed> $report
     */
    public function xlsxResponse(array $report, string $filename): Response
    {
        /** @var array{students: int, items: int, correct: int, incorrect: int, unanswered: int, attempts: int, percent: ?int, suppressed: bool} $s */
        $s = $report['summary'];
        /** @var list<string> $labels */
        $labels = $report['filter_labels'];
        $rows = [self::r('Testlig · Başarı raporu'), self::r('Süzgeç', implode(' · ', $labels)), self::r('')];
        $rows[] = self::r('Sonucu olan öğrenci', (string) $s['students']);
        $rows[] = self::r('Çözülen soru', $s['suppressed'] ? 'gizli' : (string) $s['items']);
        $rows[] = self::r('Doğru / yanlış / boş', $s['suppressed'] ? 'gizli' : $s['correct'].' / '.$s['incorrect'].' / '.$s['unanswered']);
        $rows[] = self::r('Doğru oranı', null === $s['percent'] ? '' : '%'.$s['percent']);
        $rows[] = self::r('');
        $rows[] = self::r('Ünite', 'Kazanım kodu', 'Kazanım', 'Öğrenci', 'Soru', 'Doğru oranı');
        /** @var list<array{unit: string, students: int, items: int, percent: ?int, suppressed: bool, outcomes: list<array{code: ?string, description: string, students: int, items: int, percent: ?int, suppressed: bool}>}> $tree */
        $tree = $report['tree'];
        foreach ($tree as $unit) {
            $rows[] = self::r($unit['unit'], '', '', (string) $unit['students'], $this->n($unit), $this->p($unit));
            foreach ($unit['outcomes'] as $o) {
                $rows[] = self::r('', (string) $o['code'], $o['description'], (string) $o['students'], $this->n($o), $this->p($o));
            }
        }
        /** @var list<array{name: string, students: int, items: int, percent: ?int, suppressed: bool}> $ranking */
        $ranking = $report['ranking'];
        if ([] !== $ranking) {
            $rows[] = self::r('');
            $rows[] = self::r(['province' => 'İl', 'district' => 'İlçe', 'school' => 'Okul', 'classroom' => 'Sınıf'][(string) $report['ranking_level']] ?? 'Bölge', 'Öğrenci', 'Soru', 'Doğru oranı');
            foreach ($ranking as $r) {
                $rows[] = self::r($r['name'], (string) $r['students'], $this->n($r), $this->p($r));
            }
        }
        /** @var list<array{name: string, items: int, correct: int, percent: ?int}> $students */
        $students = $report['students'] ?? [];
        if ([] !== $students) {
            $rows[] = self::r('');
            $rows[] = self::r('Öğrenci', 'Soru', 'Doğru', 'Doğru oranı');
            foreach ($students as $st) {
                $rows[] = self::r($st['name'], (string) $st['items'], (string) $st['correct'], null === $st['percent'] ? 'az veri' : '%'.$st['percent']);
            }
        }
        $rows[] = self::r('');
        $rows[] = self::r(\sprintf('%d öğrencinin altındaki gruplar ve %d sorunun altındaki kazanımlar gösterilmez.', (int) $report['min_students'], (int) $report['min_items']));

        $response = new Response($this->spreadsheet->xlsxFromRows($rows));
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $filename, 'rapor.xlsx'));
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /**
     * @return list<string>
     */
    private static function r(string ...$cells): array
    {
        return array_values($cells);
    }

    /**
     * @return list<string>
     */
    private function labels(NationalReportFilter $filter): array
    {
        $out = [];
        foreach ([$filter->provinceId, $filter->districtId, $filter->schoolId] as $id) {
            $name = $this->options->locationName($id);
            if (null !== $name) {
                $out[] = $name;
            }
        }
        if ([] === $out) {
            $out[] = 'Türkiye geneli';
        }
        if (null !== $filter->grade) {
            $out[] = $filter->grade.'. sınıf';
        }
        if (null !== $filter->from || null !== $filter->to) {
            $tz = new \DateTimeZone('Europe/Istanbul');
            $out[] = ($filter->from?->setTimezone($tz)->format('d.m.Y') ?? '…').' – '.($filter->to?->setTimezone($tz)->format('d.m.Y') ?? '…');
        }

        return $out;
    }

    /**
     * @param array{items: int, suppressed: bool} $cell
     */
    private function n(array $cell): string
    {
        return $cell['suppressed'] ? 'gizli' : (string) $cell['items'];
    }

    /**
     * @param array{percent: ?int, suppressed: bool} $cell
     */
    private function p(array $cell): string
    {
        if ($cell['suppressed']) {
            return 'gizli';
        }

        return null === $cell['percent'] ? 'az veri' : '%'.$cell['percent'];
    }
}
