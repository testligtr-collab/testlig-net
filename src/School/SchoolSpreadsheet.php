<?php

declare(strict_types=1);

namespace App\School;

/**
 * Reads and writes the school list spreadsheet (CSV or XLSX) without an external library.
 * XLSX files are ZIP archives of XML; only the first worksheet and shared strings are read.
 */
final class SchoolSpreadsheet
{
    public const HEADERS = ['İl', 'İlçe', 'Okul adı', 'Tür', 'Kademe', 'MEB kodu'];
    public const MAX_ROWS = 100000;
    public const MAX_UPLOAD_BYTES = 10 * 1024 * 1024;
    private const MAX_XML_BYTES = 80 * 1024 * 1024;

    /**
     * @return list<list<string>>
     */
    public function read(string $path, string $originalName): array
    {
        $extension = strtolower(pathinfo($originalName, \PATHINFO_EXTENSION));
        if ('csv' === $extension || 'txt' === $extension) {
            return $this->readCsv($path);
        }
        if ('xlsx' === $extension) {
            return $this->readXlsx($path);
        }

        throw new \InvalidArgumentException('Yalnız .csv veya .xlsx dosyası yüklenebilir.');
    }

    private static function csvCell(string $value): string
    {
        if (str_contains($value, ';') || str_contains($value, '"') || str_contains($value, "\n") || str_contains($value, "\r")) {
            return '"'.str_replace('"', '""', $value).'"';
        }

        return $value;
    }

    public function csvTemplate(): string
    {
        $handle = fopen('php://temp', 'w+');
        if (false === $handle) {
            throw new \RuntimeException('Template could not be created.');
        }
        fwrite($handle, "\xEF\xBB\xBF");
        foreach ([
            self::HEADERS,
            ['İstanbul', 'Kadıköy', 'Kadıköy Atatürk Ortaokulu', 'Devlet', 'Ortaokul', '751234'],
            ['İstanbul', 'Kadıköy', 'Doğa Koleji Göztepe', 'Özel', 'İlkokul · Ortaokul · Lise', '990017'],
        ] as $row) {
            fwrite($handle, implode(';', array_map(self::csvCell(...), $row))."\n");
        }
        rewind($handle);
        $content = (string) stream_get_contents($handle);
        fclose($handle);

        return $content;
    }

    public function xlsxTemplate(): string
    {
        return $this->xlsx([
            self::HEADERS,
            ['İstanbul', 'Kadıköy', 'Kadıköy Atatürk Ortaokulu', 'Devlet', 'Ortaokul', '751234'],
            ['İstanbul', 'Kadıköy', 'Doğa Koleji Göztepe', 'Özel', 'İlkokul · Ortaokul · Lise', '990017'],
        ]);
    }

    /**
     * Writes any small table as XLSX (first row is the header). Used by other imports.
     *
     * @param list<list<string>> $rows
     */
    public function xlsxFromRows(array $rows): string
    {
        return $this->xlsx($rows);
    }

    /**
     * Writes any small table as semicolon CSV with a UTF-8 BOM (opens correctly in Excel).
     *
     * @param list<list<string>> $rows
     */
    public function csvFromRows(array $rows): string
    {
        $out = "\xEF\xBB\xBF";
        foreach ($rows as $row) {
            $out .= implode(';', array_map(self::csvCell(...), $row))."\n";
        }

        return $out;
    }

    /**
     * @return list<list<string>>
     */
    private function readCsv(string $path): array
    {
        $handle = fopen($path, 'r');
        if (false === $handle) {
            throw new \InvalidArgumentException('Dosya okunamadı.');
        }

        $first = (string) fgets($handle);
        $first = preg_replace('/^\xEF\xBB\xBF/', '', $first) ?? $first;
        $delimiter = ',';
        $semicolons = substr_count($first, ';');
        $tabs = substr_count($first, "\t");
        if ($semicolons > substr_count($first, ',') && $semicolons >= $tabs) {
            $delimiter = ';';
        } elseif ($tabs > substr_count($first, ',') && $tabs > $semicolons) {
            $delimiter = "\t";
        }
        rewind($handle);

        $rows = [];
        $line = 0;
        while (false !== ($row = fgetcsv($handle, 0, $delimiter, '"', '\\'))) {
            ++$line;
            if (1 === $line && isset($row[0])) {
                $row[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $row[0]) ?? (string) $row[0];
            }
            if ([null] === $row) {
                $rows[] = [];
                continue;
            }
            $rows[] = array_map(static fn (?string $cell): string => self::clean((string) $cell), $row);
            if (\count($rows) > self::MAX_ROWS + 1) {
                fclose($handle);
                throw new \InvalidArgumentException(\sprintf('Dosyada en fazla %d satır olabilir.', self::MAX_ROWS));
            }
        }
        fclose($handle);

        return $rows;
    }

    /**
     * @return list<list<string>>
     */
    private function readXlsx(string $path): array
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \InvalidArgumentException('Bu sunucuda Excel dosyası okunamıyor. Dosyayı CSV olarak kaydedip yükleyin.');
        }
        $zip = new \ZipArchive();
        if (true !== $zip->open($path)) {
            throw new \InvalidArgumentException('Excel dosyası açılamadı. Dosyanın .xlsx biçiminde olduğundan emin olun.');
        }

        try {
            $sheetName = $this->firstSheetName($zip);
            $sheetXml = $this->entry($zip, $sheetName);
            if (null === $sheetXml) {
                throw new \InvalidArgumentException('Excel dosyasında çalışma sayfası bulunamadı.');
            }
            $shared = [];
            $sharedXml = $this->entry($zip, 'xl/sharedStrings.xml');
            if (null !== $sharedXml) {
                $doc = $this->xml($sharedXml);
                foreach ($doc->getElementsByTagNameNS('*', 'si') as $si) {
                    $text = '';
                    foreach ($si->getElementsByTagNameNS('*', 't') as $t) {
                        $text .= $t->textContent;
                    }
                    $shared[] = $text;
                }
            }

            $doc = $this->xml($sheetXml);
            $rows = [];
            foreach ($doc->getElementsByTagNameNS('*', 'row') as $rowNode) {
                $rowNumber = (int) $rowNode->getAttribute('r');
                if ($rowNumber < 1) {
                    $rowNumber = \count($rows) + 1;
                }
                while (\count($rows) < $rowNumber - 1) {
                    $rows[] = [];
                }
                $cells = [];
                $next = 0;
                foreach ($rowNode->getElementsByTagNameNS('*', 'c') as $cell) {
                    $ref = $cell->getAttribute('r');
                    $index = '' !== $ref ? self::columnIndex($ref) : $next;
                    $next = $index + 1;
                    $type = $cell->getAttribute('t');
                    $value = '';
                    if ('inlineStr' === $type) {
                        foreach ($cell->getElementsByTagNameNS('*', 't') as $t) {
                            $value .= $t->textContent;
                        }
                    } else {
                        $v = $cell->getElementsByTagNameNS('*', 'v')->item(0);
                        $value = null === $v ? '' : $v->textContent;
                        if ('s' === $type) {
                            $value = $shared[(int) $value] ?? '';
                        } elseif ('' === $type && is_numeric($value) && str_contains($value, '.')) {
                            $value = rtrim(rtrim($value, '0'), '.');
                        }
                    }
                    if ($index < 50) {
                        $cells[$index] = self::clean($value);
                    }
                }
                if ([] !== $cells) {
                    $max = max(array_keys($cells));
                    $line = [];
                    for ($i = 0; $i <= $max; ++$i) {
                        $line[] = $cells[$i] ?? '';
                    }
                    $cells = $line;
                }
                $rows[$rowNumber - 1] = $cells;
                if (\count($rows) > self::MAX_ROWS + 1) {
                    throw new \InvalidArgumentException(\sprintf('Dosyada en fazla %d satır olabilir.', self::MAX_ROWS));
                }
            }
            for ($i = 0, $n = \count($rows); $i < $n; ++$i) {
                $rows[$i] ??= [];
            }

            return array_values($rows);
        } finally {
            $zip->close();
        }
    }

    private function firstSheetName(\ZipArchive $zip): string
    {
        $workbook = $this->entry($zip, 'xl/workbook.xml');
        $rels = $this->entry($zip, 'xl/_rels/workbook.xml.rels');
        if (null !== $workbook && null !== $rels) {
            $wb = $this->xml($workbook);
            $sheet = $wb->getElementsByTagNameNS('*', 'sheet')->item(0);
            if ($sheet instanceof \DOMElement) {
                $rid = $sheet->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
                if ('' === $rid) {
                    $rid = $sheet->getAttribute('r:id');
                }
                foreach ($this->xml($rels)->getElementsByTagNameNS('*', 'Relationship') as $rel) {
                    if ($rel->getAttribute('Id') === $rid) {
                        $target = ltrim($rel->getAttribute('Target'), '/');

                        return str_starts_with($target, 'xl/') ? $target : 'xl/'.$target;
                    }
                }
            }
        }

        return 'xl/worksheets/sheet1.xml';
    }

    private function entry(\ZipArchive $zip, string $name): ?string
    {
        $stat = $zip->statName($name);
        if (false === $stat) {
            return null;
        }
        if ($stat['size'] > self::MAX_XML_BYTES) {
            throw new \InvalidArgumentException('Excel dosyasının içeriği çok büyük.');
        }
        $content = $zip->getFromName($name);

        return false === $content ? null : $content;
    }

    private function xml(string $content): \DOMDocument
    {
        if (false !== stripos($content, '<!DOCTYPE')) {
            throw new \InvalidArgumentException('Excel dosyası desteklenmeyen bir yapı içeriyor.');
        }
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $doc->loadXML($content, \LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded) {
            throw new \InvalidArgumentException('Excel dosyasının içeriği okunamadı.');
        }

        return $doc;
    }

    private static function columnIndex(string $ref): int
    {
        $letters = preg_replace('/[^A-Z]/', '', strtoupper($ref)) ?? '';
        $index = 0;
        foreach (str_split($letters) as $letter) {
            $index = $index * 26 + (\ord($letter) - 64);
        }

        return max(0, $index - 1);
    }

    private static function clean(string $value): string
    {
        if (!mb_check_encoding($value, 'UTF-8')) {
            $value = mb_convert_encoding($value, 'UTF-8', 'Windows-1254');
        }

        return trim($value);
    }

    /**
     * @param list<list<string>> $rows
     */
    private function xlsx(array $rows): string
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('ZipArchive is required to write XLSX.');
        }
        $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        foreach ($rows as $r => $row) {
            $sheet .= '<row r="'.($r + 1).'">';
            foreach ($row as $c => $value) {
                $ref = \chr(65 + $c).($r + 1);
                $sheet .= '<c r="'.$ref.'" t="inlineStr"><is><t xml:space="preserve">'.htmlspecialchars($value, \ENT_XML1 | \ENT_QUOTES, 'UTF-8').'</t></is></c>';
            }
            $sheet .= '</row>';
        }
        $sheet .= '</sheetData></worksheet>';

        $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
        if (false === $tmp) {
            throw new \RuntimeException('Temporary file could not be created.');
        }
        $zip = new \ZipArchive();
        $zip->open($tmp, \ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Okul listesi" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
        $zip->close();
        $content = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $content;
    }
}
