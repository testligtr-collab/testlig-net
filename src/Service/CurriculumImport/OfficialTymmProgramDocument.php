<?php

declare(strict_types=1);

namespace App\Service\CurriculumImport;

use App\Exception\CurriculumImportException;

/**
 * One TYMM-2026 program file (schema_version 2) from data/curriculum/meb/tymm-2026/full.
 *
 * Outcomes are unique per program. A theme lists the outcomes it covers together with
 * the theme-specific process components; Türkçe repeats one outcome in several themes.
 */
final class OfficialTymmProgramDocument
{
    public const SCHEMA_VERSION = 2;
    public const PROGRAM_VERSION = 'TYMM-2026';

    private const SUBJECT_CODE = '/^[a-z][a-z0-9_]{1,63}$/';
    private const ENTITY_CODE = '/^[a-z][a-z0-9_]{0,63}$/';
    private const OFFICIAL_CODE = '/^[A-ZÇĞİÖŞÜ]{1,6}(?:\.[A-ZÇĞİÖŞÜ]{1,3})*\.\d{1,2}(?:\.[A-Za-z0-9]{1,6}){1,3}$/u';

    /**
     * @param list<array{position: int, code: string, officialCode: string, description: string, skillArea: ?string}>                                                                                                                             $outcomes
     * @param list<array{position: int, themeNumber: int, title: string, hours: ?int, tymmUnitId: int, tymmUrl: string, summary: ?string, contentFramework: list<string>, outcomes: list<array{officialCode: string, components: list<string>}>}> $themes
     */
    private function __construct(
        public readonly string $subjectCode,
        public readonly string $subjectName,
        public readonly string $programCode,
        public readonly string $programVersion,
        public readonly int $gradeLevel,
        public readonly string $retrievedAt,
        public readonly array $outcomes,
        public readonly array $themes,
    ) {
    }

    /**
     * @param array<mixed> $raw
     */
    public static function fromArray(array $raw): self
    {
        if (self::SCHEMA_VERSION !== ($raw['schema_version'] ?? null)) {
            throw self::invalid('schema_version must be 2.');
        }
        $source = self::map($raw['source'] ?? null, 'source');
        if ('https://tymm.meb.gov.tr' !== ($source['site'] ?? null) || self::PROGRAM_VERSION !== ($source['version'] ?? null)) {
            throw self::invalid('source must be tymm.meb.gov.tr TYMM-2026.');
        }
        $retrievedAt = self::text($source['retrieved_at'] ?? null, 'source.retrieved_at', 64);

        $subjectCode = self::text($raw['subject_code'] ?? null, 'subject_code', 64);
        if (1 !== preg_match(self::SUBJECT_CODE, $subjectCode)) {
            throw self::invalid('subject_code is invalid.');
        }
        $subjectName = self::text($raw['subject_name'] ?? null, 'subject_name', 180);

        $program = self::map($raw['program'] ?? null, 'program');
        $programCode = self::text($program['code'] ?? null, 'program.code', 64);
        if (1 !== preg_match(self::ENTITY_CODE, $programCode)) {
            throw self::invalid('program.code is invalid.');
        }
        if (self::PROGRAM_VERSION !== ($program['version'] ?? null)) {
            throw self::invalid('program.version must be TYMM-2026.');
        }
        $grade = $program['grade_level'] ?? null;
        if (!\is_int($grade) || $grade < 1 || $grade > 12) {
            throw self::invalid('program.grade_level must be 1-12.');
        }
        // Some official programs (e.g. Türk Dili ve Edebiyatı, music-school modules) number outcomes
        // without the grade; the file must say so explicitly, otherwise the grade check stays strict.
        $codesWithoutGrade = $raw['codes_without_grade'] ?? false;
        if (!\is_bool($codesWithoutGrade)) {
            throw self::invalid('codes_without_grade must be a boolean.');
        }

        $outcomes = self::outcomes($raw['outcomes'] ?? null, $codesWithoutGrade ? null : $grade);
        $known = [];
        foreach ($outcomes as $outcome) {
            $known[$outcome['officialCode']] = true;
        }
        $themes = self::themes($raw['themes'] ?? null, $known);

        if (($raw['expected_outcome_count'] ?? null) !== \count($outcomes)) {
            throw self::invalid('expected_outcome_count does not match.');
        }
        if (($raw['expected_theme_count'] ?? null) !== \count($themes)) {
            throw self::invalid('expected_theme_count does not match.');
        }
        $linked = [];
        foreach ($themes as $theme) {
            foreach ($theme['outcomes'] as $link) {
                $linked[$link['officialCode']] = true;
            }
        }
        if (\count($linked) !== \count($known)) {
            throw self::invalid('Every outcome must belong to at least one theme.');
        }

        return new self($subjectCode, $subjectName, $programCode, self::PROGRAM_VERSION, $grade, $retrievedAt, $outcomes, $themes);
    }

    public function linkCount(): int
    {
        $count = 0;
        foreach ($this->themes as $theme) {
            $count += \count($theme['outcomes']);
        }

        return $count;
    }

    /**
     * @return list<array{position: int, code: string, officialCode: string, description: string, skillArea: ?string}>
     */
    private static function outcomes(mixed $raw, ?int $grade): array
    {
        if (!\is_array($raw) || !array_is_list($raw) || [] === $raw) {
            throw self::invalid('outcomes must be a non-empty list.');
        }
        $out = [];
        $codes = [];
        $official = [];
        foreach ($raw as $i => $row) {
            $row = self::map($row, 'outcomes['.$i.']');
            $code = self::text($row['code'] ?? null, 'outcome code', 64);
            if (1 !== preg_match(self::ENTITY_CODE, $code)) {
                throw self::invalid('outcome code is invalid: '.$code);
            }
            $officialCode = self::text($row['official_code'] ?? null, 'official_code', 64);
            if (1 !== preg_match(self::OFFICIAL_CODE, $officialCode)) {
                throw self::invalid('official_code is invalid: '.$officialCode);
            }
            if (null !== $grade && !\in_array((string) $grade, \array_slice(explode('.', $officialCode), 0, 3), true)) {
                throw self::invalid('official_code does not match the grade: '.$officialCode);
            }
            if (isset($codes[$code]) || isset($official[$officialCode])) {
                throw self::invalid('Duplicate outcome code: '.$officialCode);
            }
            $codes[$code] = true;
            $official[$officialCode] = true;
            if (($row['position'] ?? null) !== $i + 1) {
                throw self::invalid('Outcome positions must be 1..n.');
            }
            $skill = $row['skill_area'] ?? null;
            $out[] = [
                'position' => $i + 1,
                'code' => $code,
                'officialCode' => $officialCode,
                'description' => self::text($row['description'] ?? null, 'description', 500),
                'skillArea' => null === $skill ? null : self::text($skill, 'skill_area', 180),
            ];
        }

        return $out;
    }

    /**
     * @param array<string, true> $known
     *
     * @return list<array{position: int, themeNumber: int, title: string, hours: ?int, tymmUnitId: int, tymmUrl: string, summary: ?string, contentFramework: list<string>, outcomes: list<array{officialCode: string, components: list<string>}>}>
     */
    private static function themes(mixed $raw, array $known): array
    {
        if (!\is_array($raw) || !array_is_list($raw) || [] === $raw) {
            throw self::invalid('themes must be a non-empty list.');
        }
        $out = [];
        $units = [];
        foreach ($raw as $i => $row) {
            $row = self::map($row, 'themes['.$i.']');
            if (($row['position'] ?? null) !== $i + 1) {
                throw self::invalid('Theme positions must be 1..n.');
            }
            $number = $row['theme_number'] ?? null;
            $unitId = $row['tymm_unit_id'] ?? null;
            if (!\is_int($number) || $number < 1 || !\is_int($unitId) || $unitId < 1 || isset($units[$unitId])) {
                throw self::invalid('Theme number or TYMM unit id is invalid.');
            }
            $units[$unitId] = true;
            $url = self::text($row['tymm_url'] ?? null, 'tymm_url', 255);
            if ('https://tymm.meb.gov.tr/x/unite/'.$unitId !== $url) {
                throw self::invalid('tymm_url does not match tymm_unit_id.');
            }
            $hours = $row['hours'] ?? null;
            if (null !== $hours && (!\is_int($hours) || $hours < 1)) {
                throw self::invalid('hours must be a positive integer.');
            }
            $summary = $row['summary'] ?? null;
            $framework = $row['content_framework'] ?? [];
            if (!\is_array($framework) || !array_is_list($framework)) {
                throw self::invalid('content_framework must be a list.');
            }
            $links = $row['outcomes'] ?? null;
            if (!\is_array($links) || !array_is_list($links) || [] === $links) {
                throw self::invalid('Theme '.$number.' has no outcomes.');
            }
            $themeLinks = [];
            $seen = [];
            foreach ($links as $link) {
                $link = self::map($link, 'theme outcome');
                $officialCode = self::text($link['official_code'] ?? null, 'theme official_code', 64);
                if (!isset($known[$officialCode])) {
                    throw self::invalid('Theme '.$number.' links an unknown outcome: '.$officialCode);
                }
                if (isset($seen[$officialCode])) {
                    throw self::invalid('Theme '.$number.' links an outcome twice: '.$officialCode);
                }
                $seen[$officialCode] = true;
                $components = $link['components'] ?? [];
                if (!\is_array($components) || !array_is_list($components)) {
                    throw self::invalid('components must be a list.');
                }
                $themeLinks[] = [
                    'officialCode' => $officialCode,
                    'components' => array_map(static fn (mixed $c): string => self::text($c, 'component', 2000), $components),
                ];
            }
            $out[] = [
                'position' => $i + 1,
                'themeNumber' => $number,
                'title' => self::text($row['title'] ?? null, 'theme title', 180),
                'hours' => $hours,
                'tymmUnitId' => $unitId,
                'tymmUrl' => $url,
                'summary' => null === $summary ? null : self::text($summary, 'summary', 4000),
                'contentFramework' => array_map(static fn (mixed $c): string => self::text($c, 'content_framework', 2000), $framework),
                'outcomes' => $themeLinks,
            ];
        }

        return $out;
    }

    /**
     * @return array<mixed>
     */
    private static function map(mixed $value, string $field): array
    {
        if (!\is_array($value) || ([] !== $value && array_is_list($value))) {
            throw self::invalid($field.' must be a mapping.');
        }

        return $value;
    }

    private static function text(mixed $value, string $field, int $max): string
    {
        if (!\is_string($value)) {
            throw self::invalid($field.' must be text.');
        }
        $value = trim($value);
        if ('' === $value || mb_strlen($value) > $max) {
            throw self::invalid($field.' is empty or too long.');
        }

        return $value;
    }

    private static function invalid(string $message): CurriculumImportException
    {
        return CurriculumImportException::invalidInput('TYMM program file: '.$message);
    }
}
