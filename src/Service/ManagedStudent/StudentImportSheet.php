<?php

declare(strict_types=1);

namespace App\Service\ManagedStudent;

use App\School\SchoolSpreadsheet;

/**
 * Student list file for bulk account creation (Görev 82 PR C): XLSX or CSV with the
 * columns ad, soyad, okul_no, sinif, sube.
 */
final class StudentImportSheet
{
    public const HEADERS = ['ad', 'soyad', 'okul_no', 'sinif', 'sube'];
    public const MAX_UPLOAD_BYTES = 2 * 1024 * 1024;

    private const ALIASES = [
        'ad' => ['ad', 'adi', 'isim'],
        'soyad' => ['soyad', 'soyadi'],
        'okul_no' => ['okul_no', 'okulno', 'no', 'numara', 'okul numarasi'],
        'sinif' => ['sinif', 'sinif duzeyi'],
        'sube' => ['sube'],
    ];

    public function __construct(private readonly SchoolSpreadsheet $spreadsheet)
    {
    }

    /**
     * @return list<StudentImportRow>
     */
    public function read(string $path, string $originalName): array
    {
        $rows = $this->spreadsheet->read($path, $originalName);
        $header = null;
        /** @var array<string, int> $columns */
        $columns = [];
        $out = [];
        foreach ($rows as $index => $cells) {
            if ('' === trim(implode('', $cells))) {
                continue;
            }
            if (null === $header) {
                $header = $cells;
                $columns = $this->columns($cells);
                continue;
            }
            $out[] = new StudentImportRow(
                $index + 1,
                $cells[$columns['ad'] ?? -1] ?? '',
                $cells[$columns['soyad'] ?? -1] ?? '',
                $cells[$columns['okul_no'] ?? -1] ?? '',
                $cells[$columns['sinif'] ?? -1] ?? '',
                $cells[$columns['sube'] ?? -1] ?? '',
            );
            if (\count($out) > ManagedStudentAccountManager::MAX_ROWS) {
                throw new \InvalidArgumentException(\sprintf('Tek dosyada en çok %d öğrenci olabilir.', ManagedStudentAccountManager::MAX_ROWS));
            }
        }
        if (null === $header) {
            throw new \InvalidArgumentException('Dosya boş.');
        }

        return $out;
    }

    public function xlsxTemplate(): string
    {
        return $this->spreadsheet->xlsxFromRows($this->templateRows());
    }

    public function csvTemplate(): string
    {
        return $this->spreadsheet->csvFromRows($this->templateRows());
    }

    /**
     * @param list<list<string>> $rows
     */
    public function csv(array $rows): string
    {
        return $this->spreadsheet->csvFromRows($rows);
    }

    /**
     * @return list<list<string>>
     */
    private function templateRows(): array
    {
        return [self::HEADERS, ['Elif', 'Yılmaz', '101', '5', 'A'], ['Çağrı', 'Öztürk', '102', '5', 'A']];
    }

    /**
     * @param list<string> $cells
     *
     * @return array<string, int>
     */
    private function columns(array $cells): array
    {
        $found = [];
        foreach ($cells as $i => $cell) {
            $key = $this->headerKey($cell);
            foreach (self::ALIASES as $column => $aliases) {
                if (!isset($found[$column]) && \in_array($key, $aliases, true)) {
                    $found[$column] = $i;
                }
            }
        }
        $missing = array_diff(self::HEADERS, array_keys($found));
        if ([] !== $missing) {
            throw new \InvalidArgumentException('İlk satırda şu sütunlar olmalı: '.implode(', ', self::HEADERS).'. Eksik: '.implode(', ', $missing).'. Şablonu indirip kullan.');
        }

        return $found;
    }

    private function headerKey(string $cell): string
    {
        $cell = strtr(trim($cell), ['ç' => 'c', 'Ç' => 'c', 'ğ' => 'g', 'Ğ' => 'g', 'ı' => 'i', 'I' => 'i', 'İ' => 'i', 'ö' => 'o', 'Ö' => 'o', 'ş' => 's', 'Ş' => 's', 'ü' => 'u', 'Ü' => 'u']);
        $cell = mb_strtolower($cell, 'UTF-8');

        return 'okul no' === trim((string) preg_replace('/[\s_.-]+/', ' ', $cell)) ? 'okul_no' : trim((string) preg_replace('/\s+/', ' ', str_replace(['_', '.'], ' ', $cell)));
    }
}
