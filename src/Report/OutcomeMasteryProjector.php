<?php

declare(strict_types=1);

namespace App\Report;

use App\Enum\AssessmentAttemptStatus;
use App\Enum\ItemScoreOutcome;
use App\Enum\ResultReleaseStatus;
use App\Enum\ScoringRunStatus;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Görev 84 PR A: rebuilds outcome_mastery_snapshots for one student from immutable
 * scoring facts. Sources:
 *  - institution deliveries: only attempts whose result is currently released;
 *  - the student's own platform practice: the latest completed scoring run.
 * Only the primary outcome alignment counts, so one item is counted once. Items without
 * a primary alignment are kept per subject as "outcome unknown".
 */
final class OutcomeMasteryProjector
{
    public function __construct(
        private readonly Connection $connection,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return int rows written
     */
    public function rebuildForUser(Uuid $userId): int
    {
        return $this->connection->transactional(static function (Connection $connection) use ($userId): int {
            $connection->executeStatement('DELETE FROM outcome_mastery_snapshots WHERE user_id = :u', ['u' => $userId->toBinary()]);

            return (int) $connection->executeStatement(
                'INSERT INTO outcome_mastery_snapshots
                    (user_id, outcome_key, subject_id, learning_outcome_id, correct_count, total_count,
                     awarded_points, maximum_points, last_attempt_at, updated_at)
                 SELECT :u,
                        COALESCE(LOWER(HEX(qra.learning_outcome_id)), CONCAT(\'u\', LOWER(HEX(q.subject_id)))),
                        q.subject_id,
                        qra.learning_outcome_id,
                        SUM(CASE WHEN s.outcome = :correct OR (s.outcome = :manual AND s.awarded_points >= s.maximum_points AND s.maximum_points > 0) THEN 1 ELSE 0 END),
                        COUNT(*),
                        SUM(s.awarded_points),
                        SUM(s.maximum_points),
                        MAX(src.finished_at),
                        UTC_TIMESTAMP()
                 FROM (
                     SELECT sr.id AS run_id, COALESCE(a.submitted_at, sr.completed_at, a.started_at) AS finished_at
                     FROM assessment_result_active_release_guards g
                     INNER JOIN assessment_result_releases r ON r.id = g.release_id AND r.status = :released
                     INNER JOIN assessment_scoring_runs sr ON sr.id = r.scoring_run_id AND sr.status = :completed
                     INNER JOIN assessment_attempts a ON a.id = r.attempt_id AND a.user_id = :u AND a.status <> :cancelled
                     UNION
                     SELECT sr.id AS run_id, COALESCE(a.submitted_at, sr.completed_at, a.started_at) AS finished_at
                     FROM assessment_platform_practices p
                     INNER JOIN assessment_attempts a ON a.delivery_id = p.delivery_id AND a.user_id = p.user_id AND a.status <> :cancelled
                     INNER JOIN assessment_scoring_runs sr ON sr.attempt_id = a.id AND sr.status = :completed
                     WHERE p.user_id = :u
                       AND sr.run_number = (
                           SELECT MAX(sr2.run_number) FROM assessment_scoring_runs sr2
                           WHERE sr2.attempt_id = a.id AND sr2.status = :completed
                       )
                 ) src
                 INNER JOIN assessment_item_scores s ON s.scoring_run_id = src.run_id
                 INNER JOIN questions q ON q.id = s.question_id
                 LEFT JOIN question_revision_alignments qra ON qra.revision_id = s.question_revision_id AND qra.is_primary = 1
                 WHERE s.outcome IN (:counted)
                 GROUP BY q.subject_id, qra.learning_outcome_id',
                [
                    'u' => $userId->toBinary(),
                    'correct' => ItemScoreOutcome::Correct->value,
                    'manual' => ItemScoreOutcome::ManuallyGraded->value,
                    'released' => ResultReleaseStatus::Released->value,
                    'completed' => ScoringRunStatus::Completed->value,
                    'cancelled' => AssessmentAttemptStatus::Cancelled->value,
                    'counted' => [
                        ItemScoreOutcome::Correct->value,
                        ItemScoreOutcome::Incorrect->value,
                        ItemScoreOutcome::Unanswered->value,
                        ItemScoreOutcome::ManuallyGraded->value,
                    ],
                ],
                ['counted' => ArrayParameterType::STRING],
            );
        });
    }

    /**
     * Same as rebuildForUser() but never throws: used right after a release or practice so a
     * projection problem can never block the student. The nightly rebuild repairs any gap.
     */
    public function refreshQuietly(Uuid $userId): void
    {
        try {
            $this->rebuildForUser($userId);
        } catch (\Throwable $exception) {
            $this->logger->warning('Outcome mastery refresh failed.', [
                'user_id' => $userId->toRfc4122(),
                'exception' => $exception::class,
            ]);
        }
    }

    /**
     * Students that have at least one scored attempt, in id order, page by page.
     *
     * @return list<Uuid>
     */
    public function studentsWithScores(?Uuid $after, int $limit): array
    {
        $rows = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT a.user_id FROM assessment_attempts a
             INNER JOIN assessment_scoring_runs sr ON sr.attempt_id = a.id AND sr.status = :completed
             WHERE (:after IS NULL OR a.user_id > :after)
             ORDER BY a.user_id ASC
             LIMIT '.max(1, min(1000, $limit)),
            ['completed' => ScoringRunStatus::Completed->value, 'after' => $after?->toBinary()],
        );

        return array_map(static fn (mixed $id): Uuid => Uuid::fromBinary((string) $id), $rows);
    }
}
