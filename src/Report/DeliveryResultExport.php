<?php

declare(strict_types=1);

namespace App\Report;

use App\Dto\InstitutionDeliveryResultPage;
use App\Dto\InstitutionDeliveryStudentResult;
use App\School\SchoolSpreadsheet;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * M13: a delivery's results as an Excel file. Columns match the result page; nothing more.
 */
final class DeliveryResultExport
{
    public function __construct(private readonly SchoolSpreadsheet $spreadsheet)
    {
    }

    /**
     * @param list<InstitutionDeliveryStudentResult> $students
     */
    public function xlsxResponse(InstitutionDeliveryResultPage $page, array $students): Response
    {
        $rows = [['Öğrenci', 'Durum', 'Başlangıç', 'Bitiş', 'Doğru', 'Yanlış', 'Boş', 'Puan', 'En yüksek puan', 'Yüzde']];
        foreach ($students as $student) {
            $rows[] = [
                $student->name,
                $student->statusLabel,
                $student->startedAt ?? '',
                $student->completedAt ?? '',
                null === $student->correct ? '' : (string) $student->correct,
                null === $student->incorrect ? '' : (string) $student->incorrect,
                null === $student->unanswered ? '' : (string) $student->unanswered,
                $student->earned ?? '',
                $student->maximum ?? '',
                $student->percentage ?? '',
            ];
        }
        $rows[] = [''];
        $rows[] = ['Test', $page->title];
        $rows[] = ['Sınıf', $page->classroomName];
        $rows[] = ['Ortalama', $page->averagePercentage ?? ''];
        $rows[] = ['Tamamlanma', $page->completionRate];

        $slug = strtolower((string) (new AsciiSlugger('tr'))->slug(trim($page->classroomName.' '.$page->title)));
        $filename = ('' === $slug ? 'sonuclar' : mb_substr($slug, 0, 80)).'.xlsx';
        $response = new Response($this->spreadsheet->xlsxFromRows($rows));
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $filename, 'sonuclar.xlsx'));
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
