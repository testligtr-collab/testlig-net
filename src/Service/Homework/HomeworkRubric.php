<?php

declare(strict_types=1);

namespace App\Service\Homework;

/**
 * X01 puanlama ölçütü (rubrik): an optional list of criteria with a maximum score each.
 * Teachers type one criterion per line as "Ölçüt adı | puan" (e.g. "Konu anlatımı | 10").
 */
final class HomeworkRubric
{
    public const MAX_CRITERIA = 10;
    public const NAME_MIN = 2;
    public const NAME_MAX = 80;
    public const POINTS_MAX = 100;

    /**
     * @return list<array{name: string, max: int}>|null null when the text is empty (no rubric)
     *
     * @throws \InvalidArgumentException with a Turkish message for the form
     */
    public static function parse(string $raw): ?array
    {
        $criteria = [];
        $names = [];
        foreach (preg_split('/\R/u', $raw) ?: [] as $index => $line) {
            $line = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $line) ?? '');
            if ('' === $line) {
                continue;
            }
            if (1 !== preg_match('/^(.+?)\s*\|\s*(\d{1,3})$/u', $line, $match)) {
                throw new \InvalidArgumentException(\sprintf('%d. satırı "Ölçüt adı | puan" biçiminde yaz (ör. "Konu anlatımı | 10").', $index + 1));
            }
            $name = preg_replace('/\s+/u', ' ', trim($match[1])) ?? '';
            $max = (int) $match[2];
            $length = mb_strlen($name, 'UTF-8');
            if ($length < self::NAME_MIN || $length > self::NAME_MAX) {
                throw new \InvalidArgumentException(\sprintf('Ölçüt adı %d–%d karakter olmalı.', self::NAME_MIN, self::NAME_MAX));
            }
            if ($max < 1 || $max > self::POINTS_MAX) {
                throw new \InvalidArgumentException(\sprintf('Her ölçütün puanı 1 ile %d arasında olmalı.', self::POINTS_MAX));
            }
            $key = mb_strtolower($name, 'UTF-8');
            if (isset($names[$key])) {
                throw new \InvalidArgumentException('Aynı ölçütü iki kez yazma.');
            }
            $names[$key] = true;
            $criteria[] = ['name' => $name, 'max' => $max];
            if (\count($criteria) > self::MAX_CRITERIA) {
                throw new \InvalidArgumentException(\sprintf('En fazla %d ölçüt yazabilirsin.', self::MAX_CRITERIA));
            }
        }

        return [] === $criteria ? null : $criteria;
    }

    /**
     * @param list<array{name: string, max: int}>|null $criteria
     */
    public static function format(?array $criteria): string
    {
        if (null === $criteria) {
            return '';
        }

        return implode("\n", array_map(static fn (array $row): string => $row['name'].' | '.$row['max'], $criteria));
    }

    /**
     * Validates posted scores against the rubric and returns a self-contained snapshot.
     *
     * @param list<array{name: string, max: int}> $criteria
     * @param array<mixed>                        $raw      posted values by criterion index
     *
     * @return array{criteria: list<array{name: string, max: int, score: int}>, total: int, max_total: int}
     *
     * @throws \InvalidArgumentException
     */
    public static function scores(array $criteria, array $raw): array
    {
        $rows = [];
        $total = 0;
        $maxTotal = 0;
        foreach ($criteria as $index => $criterion) {
            $value = $raw[$index] ?? $raw[(string) $index] ?? '';
            $value = \is_string($value) ? trim($value) : (\is_int($value) ? (string) $value : '');
            if (1 !== preg_match('/^\d{1,3}$/', $value) || (int) $value > $criterion['max']) {
                throw new \InvalidArgumentException(\sprintf('"%s" için 0 ile %d arasında bir puan gir.', $criterion['name'], $criterion['max']));
            }
            $score = (int) $value;
            $rows[] = ['name' => $criterion['name'], 'max' => $criterion['max'], 'score' => $score];
            $total += $score;
            $maxTotal += $criterion['max'];
        }

        return ['criteria' => $rows, 'total' => $total, 'max_total' => $maxTotal];
    }
}
