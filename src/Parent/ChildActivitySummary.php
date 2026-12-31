<?php

declare(strict_types=1);

namespace App\Parent;

use App\Entity\User;
use App\Enum\GradeLevel;
use App\Learning\StudentDocumentReadTracker;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Clock\ClockInterface;

/**
 * "Çocuğumun özeti" (Hüseyin, 30.12.2026): what the child did in a period (tests, videos, documents,
 * games, simulations), topic progress per lesson and the latest activity. Read-only; the caller
 * has already checked the verified parent link.
 */
final class ChildActivitySummary
{
    public const PERIODS = ['hafta' => 'Bu hafta', 'ay' => 'Bu ay', 'tum' => 'Tümü'];
    private const ZONE = 'Europe/Istanbul';

    public function __construct(
        private readonly Connection $connection,
        private readonly StudentDocumentReadTracker $documents,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @return array{
     *   period: string,
     *   tests: int, test_average: int|null,
     *   videos: int,
     *   documents_opened: int, documents_downloaded: int,
     *   games: int, game_best: int|null,
     *   simulations: int, simulation_best: int|null,
     *   lessons: list<array{name: string, done: int, doing: int, todo: int, percent: int}>,
     *   recent: list<array{kind: string, text: string, at: \DateTimeImmutable}>,
     *   empty: bool
     * }
     */
    public function forStudent(User $student, ?GradeLevel $grade, string $period): array
    {
        if (!isset(self::PERIODS[$period])) {
            $period = 'hafta';
        }
        $since = $this->since($period);
        $id = $student->getId()->toBinary();
        [$tests, $average] = $this->tests($id, $since);
        $videos = $this->count('SELECT COUNT(*) FROM student_video_watches WHERE user_id = ?'.($since ? ' AND watched_at >= ?' : ''), $id, $since);
        $docs = $this->documents->counts($student, $since);
        $interactive = $this->interactive($id, $since);
        $lessons = $grade instanceof GradeLevel ? $this->lessons($id, $grade) : [];

        $summary = [
            'period' => $period,
            'tests' => $tests,
            'test_average' => $average,
            'videos' => $videos,
            'documents_opened' => $docs['opened'],
            'documents_downloaded' => $docs['downloaded'],
            'games' => $interactive['educational_game']['count'],
            'game_best' => $interactive['educational_game']['best'],
            'simulations' => $interactive['simulation']['count'],
            'simulation_best' => $interactive['simulation']['best'],
            'lessons' => $lessons,
            'recent' => $this->recent($id),
        ];
        $summary['empty'] = 0 === $tests + $videos + $docs['opened'] + $summary['games'] + $summary['simulations'];

        return $summary;
    }

    private function since(string $period): ?\DateTimeImmutable
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone(self::ZONE));

        return match ($period) {
            'hafta' => $now->modify('monday this week')->setTime(0, 0),
            'ay' => $now->modify('first day of this month')->setTime(0, 0),
            default => null,
        };
    }

    private static function utc(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function count(string $sql, string $id, ?\DateTimeImmutable $since): int
    {
        $params = [$id];
        $types = [ParameterType::BINARY];
        if ($since instanceof \DateTimeImmutable) {
            $params[] = self::utc($since);
            $types[] = ParameterType::STRING;
        }

        return (int) $this->connection->fetchOne($sql, $params, $types);
    }

    /**
     * Finished self-study tests and the average of their latest completed score, as the weekly report counts them.
     *
     * @return array{0: int, 1: int|null}
     */
    private function tests(string $id, ?\DateTimeImmutable $since): array
    {
        $sql = 'SELECT a.id FROM assessment_attempts a
                INNER JOIN assessment_platform_practices p ON p.delivery_id = a.delivery_id AND p.user_id = a.user_id
                WHERE a.user_id = ? AND a.status IN (\'submitted\', \'expired\')';
        $params = [$id];
        $types = [ParameterType::BINARY];
        if ($since instanceof \DateTimeImmutable) {
            $sql .= ' AND COALESCE(a.submitted_at, a.expired_at) >= ?';
            $params[] = self::utc($since);
            $types[] = ParameterType::STRING;
        }
        $ids = $this->connection->fetchFirstColumn($sql, $params, $types);
        if ([] === $ids) {
            return [0, null];
        }
        $average = $this->connection->fetchOne(
            'SELECT AVG(r.percentage) FROM assessment_scoring_runs r
             WHERE r.attempt_id IN (?) AND r.status = \'completed\'
               AND r.run_number = (SELECT MAX(r2.run_number) FROM assessment_scoring_runs r2 WHERE r2.attempt_id = r.attempt_id AND r2.status = \'completed\')',
            [$ids],
            [ArrayParameterType::BINARY],
        );

        return [\count($ids), null === $average || false === $average ? null : (int) round((float) $average)];
    }

    /**
     * @return array{educational_game: array{count: int, best: int|null}, simulation: array{count: int, best: int|null}}
     */
    private function interactive(string $id, ?\DateTimeImmutable $since): array
    {
        $out = ['educational_game' => ['count' => 0, 'best' => null], 'simulation' => ['count' => 0, 'best' => null]];
        $sql = 'SELECT lc.content_type AS type, COUNT(DISTINCT ia.content_id) AS n, MAX(ia.score) AS best
                FROM interactive_attempts ia INNER JOIN learning_contents lc ON lc.id = ia.content_id
                WHERE ia.user_id = ?';
        $params = [$id];
        $types = [ParameterType::BINARY];
        if ($since instanceof \DateTimeImmutable) {
            $sql .= ' AND ia.finished_at >= ?';
            $params[] = self::utc($since);
            $types[] = ParameterType::STRING;
        }
        foreach ($this->connection->fetchAllAssociative($sql.' GROUP BY lc.content_type', $params, $types) as $row) {
            $type = (string) $row['type'];
            if (isset($out[$type])) {
                $out[$type] = ['count' => (int) $row['n'], 'best' => null === $row['best'] ? null : (int) $row['best']];
            }
        }

        return $out;
    }

    /**
     * Topic progress per published lesson of the child's grade (all time): done = completed,
     * doing = opened but not completed, todo = not opened yet.
     *
     * @return list<array{name: string, done: int, doing: int, todo: int, percent: int}>
     */
    private function lessons(string $id, GradeLevel $grade): array
    {
        $rows = $this->connection->fetchAllAssociative(
            "SELECT s.name AS name, COUNT(t.id) AS total,
                    COALESCE(SUM(p.completed_at IS NOT NULL), 0) AS done,
                    COALESCE(SUM(p.topic_id IS NOT NULL AND p.completed_at IS NULL), 0) AS doing
             FROM catalog_subjects s
             INNER JOIN catalog_units u ON u.subject_id = s.id AND u.status = 'published'
             INNER JOIN catalog_topics t ON t.unit_id = u.id AND t.status = 'published'
             LEFT JOIN student_topic_progress p ON p.topic_id = t.id AND p.user_id = ?
             WHERE s.grade_level = ? AND s.status = 'published'
             GROUP BY s.id, s.name, s.position
             ORDER BY s.position, s.name",
            [$id, $grade->value],
            [ParameterType::BINARY, ParameterType::INTEGER],
        );
        $lessons = [];
        foreach ($rows as $row) {
            $total = (int) $row['total'];
            $done = (int) $row['done'];
            $doing = (int) $row['doing'];
            $lessons[] = [
                'name' => (string) $row['name'],
                'done' => $done,
                'doing' => $doing,
                'todo' => max(0, $total - $done - $doing),
                'percent' => $total > 0 ? (int) round($done * 100 / $total) : 0,
            ];
        }

        return $lessons;
    }

    /**
     * @return list<array{kind: string, text: string, at: \DateTimeImmutable}>
     */
    private function recent(string $id): array
    {
        $events = [];
        $add = static function (string $kind, string $text, mixed $at) use (&$events): void {
            if (!\is_string($at)) {
                return;
            }
            $time = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $at, new \DateTimeZone('UTC'));
            if ($time instanceof \DateTimeImmutable) {
                $events[] = ['kind' => $kind, 'text' => $text, 'at' => $time->setTimezone(new \DateTimeZone(self::ZONE))];
            }
        };
        foreach ($this->connection->fetchAllAssociative(
            'SELECT rev.title AS title, COALESCE(a.submitted_at, a.expired_at) AS at FROM assessment_attempts a
             INNER JOIN assessment_platform_practices p ON p.delivery_id = a.delivery_id AND p.user_id = a.user_id
             INNER JOIN assessment_revisions rev ON rev.id = a.assessment_revision_id
             WHERE a.user_id = ? AND a.status IN (\'submitted\', \'expired\') ORDER BY at DESC LIMIT 5',
            [$id],
            [ParameterType::BINARY],
        ) as $row) {
            $add('test', 'Test çözdü: '.$row['title'], $row['at']);
        }
        foreach ($this->connection->fetchAllAssociative(
            'SELECT d.original_name AS name, r.last_opened_at AS at, r.downloaded_at AS dl FROM student_document_reads r
             INNER JOIN learning_document_assets d ON d.id = r.asset_id WHERE r.user_id = ? ORDER BY r.last_opened_at DESC LIMIT 5',
            [$id],
            [ParameterType::BINARY],
        ) as $row) {
            $add('document', (null !== $row['dl'] ? 'Doküman indirdi: ' : 'Doküman okudu: ').$row['name'], $row['at']);
        }
        foreach ($this->connection->fetchAllAssociative(
            'SELECT lc.title AS title, lc.content_type AS type, ia.score AS score, ia.finished_at AS at FROM interactive_attempts ia
             INNER JOIN learning_contents lc ON lc.id = ia.content_id WHERE ia.user_id = ? ORDER BY ia.finished_at DESC LIMIT 5',
            [$id],
            [ParameterType::BINARY],
        ) as $row) {
            $label = 'simulation' === $row['type'] ? 'Simülasyon' : 'Oyun';
            $add('simulation' === $row['type'] ? 'simulation' : 'game', $label.': '.$row['title'].' · skor '.(int) $row['score'], $row['at']);
        }
        foreach ($this->connection->fetchFirstColumn(
            'SELECT watched_at FROM student_video_watches WHERE user_id = ? ORDER BY watched_at DESC LIMIT 5',
            [$id],
            [ParameterType::BINARY],
        ) as $at) {
            $add('video', 'Bir konu videosunu izledi olarak işaretledi', $at);
        }
        usort($events, static fn (array $a, array $b): int => $b['at'] <=> $a['at']);

        return \array_slice($events, 0, 6);
    }
}
