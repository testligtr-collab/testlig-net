<?php

declare(strict_types=1);

namespace App\Learning;

use App\Entity\User;
use App\Enum\GradeLevel;
use App\Repository\CatalogTopicRepository;

/**
 * Per-subject and per-unit topic completion for one student, counted only over
 * published topics of the student's own grade (no other student's rows are read).
 */
final class StudentCourseProgress
{
    public function __construct(
        private readonly CatalogTopicRepository $topics,
        private readonly StudentTopicProgressTracker $tracker,
    ) {
    }

    /**
     * @return array{subjects: array<string, array{done: int, total: int, percent: int}>, units: array<string, array{done: int, total: int, percent: int}>}
     */
    public function forStudent(User $student, GradeLevel $grade): array
    {
        $completed = $this->tracker->completedTopicIds($student);
        $subjects = [];
        $units = [];
        foreach ($this->topics->findPublishedIdsByGrade($grade) as $row) {
            $done = isset($completed[$row['topic']]) ? 1 : 0;
            $subjects[$row['subject']] ??= ['done' => 0, 'total' => 0, 'percent' => 0];
            $units[$row['unit']] ??= ['done' => 0, 'total' => 0, 'percent' => 0];
            ++$subjects[$row['subject']]['total'];
            ++$units[$row['unit']]['total'];
            $subjects[$row['subject']]['done'] += $done;
            $units[$row['unit']]['done'] += $done;
        }

        return ['subjects' => self::withPercent($subjects), 'units' => self::withPercent($units)];
    }

    /**
     * @param array<string, array{done: int, total: int, percent: int}> $rows
     *
     * @return array<string, array{done: int, total: int, percent: int}>
     */
    private static function withPercent(array $rows): array
    {
        foreach ($rows as $key => $row) {
            $rows[$key]['percent'] = $row['total'] > 0 ? (int) floor($row['done'] * 100 / $row['total']) : 0;
        }

        return $rows;
    }
}
