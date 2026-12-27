<?php

declare(strict_types=1);

namespace App\Report;

use App\Analytics\AnalyticsMetricsPolicy;
use App\Attempt\Answer\AttemptAnswerEncryptor;
use App\Entity\AssessmentDelivery;
use App\Entity\QuestionRevision;
use App\Enum\ItemScoreOutcome;
use App\Enum\ScoringRunStatus;
use App\Presentation\ResultPresentation;
use App\Repository\QuestionRevisionAlignmentRepository;
use App\Repository\QuestionRevisionOptionRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * M13: teacher view of one class assignment — outcome success and item analysis.
 * Caller must already have confirmed the teacher owns the delivery.
 */
final class TeacherDeliveryAnalysis
{
    public function __construct(
        private readonly Connection $connection,
        private readonly EntityManagerInterface $entityManager,
        private readonly AnalyticsMetricsPolicy $metrics,
        private readonly ResultPresentation $presentation,
        private readonly AttemptAnswerEncryptor $encryptor,
        private readonly QuestionRevisionOptionRepository $options,
        private readonly QuestionRevisionAlignmentRepository $alignments,
    ) {
    }

    /**
     * @return array{
     *     title: string,
     *     classroom: string,
     *     scored: int,
     *     outcomes: list<array{code: string, description: string, percent: string|null, correct: int, total: int}>,
     *     items: list<array{label: string, stem: string, correctRate: string|null, blankRate: string|null, wrongOption: string|null, scored: int, correctRatio: float|null}>,
     *     hardest: list<array{label: string, stem: string, correctRate: string|null, blankRate: string|null, wrongOption: string|null, scored: int, correctRatio: float|null}>
     * }
     */
    public function forDelivery(AssessmentDelivery $delivery): array
    {
        $revision = $delivery->getAssessmentPublication()->getAssessmentRevision();
        $classroom = $delivery->getClassroom();
        $rows = $this->connection->fetchAllAssociative(
            'SELECT s.question_revision_id, MIN(ai.section_position) AS section_position, MIN(ai.item_position) AS item_position,
                    COUNT(*) AS scored,
                    SUM(CASE WHEN s.outcome = :correct THEN 1 ELSE 0 END) AS correct_count,
                    SUM(CASE WHEN s.outcome = :unanswered THEN 1 ELSE 0 END) AS blank_count
             FROM assessment_item_scores s
             INNER JOIN assessment_scoring_runs sr ON sr.id = s.scoring_run_id AND sr.status = :completed
             INNER JOIN (
                 SELECT attempt_id, MAX(run_number) AS max_run
                 FROM assessment_scoring_runs
                 WHERE delivery_id = :delivery AND status = :completed
                 GROUP BY attempt_id
             ) latest ON latest.attempt_id = sr.attempt_id AND latest.max_run = sr.run_number
             INNER JOIN assessment_attempt_items ai ON ai.id = s.attempt_item_id
             WHERE sr.delivery_id = :delivery
             GROUP BY s.question_revision_id
             ORDER BY MIN(ai.section_position) ASC, MIN(ai.item_position) ASC, s.question_revision_id ASC',
            [
                'delivery' => $delivery->getId()->toBinary(),
                'completed' => ScoringRunStatus::Completed->value,
                'correct' => ItemScoreOutcome::Correct->value,
                'unanswered' => ItemScoreOutcome::Unanswered->value,
            ],
        );

        $wrong = $this->mostWrongOptions($delivery);
        $items = [];
        $outcomeBuckets = [];
        $scoredAttempts = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM (
                 SELECT attempt_id
                 FROM assessment_scoring_runs
                 WHERE delivery_id = :delivery AND status = :completed
                 GROUP BY attempt_id
             ) latest',
            ['delivery' => $delivery->getId()->toBinary(), 'completed' => ScoringRunStatus::Completed->value],
        );

        foreach ($rows as $row) {
            $revisionId = Uuid::fromBinary((string) $row['question_revision_id']);
            $questionRevision = $this->entityManager->find(QuestionRevision::class, $revisionId);
            $scored = (int) $row['scored'];
            $correct = (int) $row['correct_count'];
            $blank = (int) $row['blank_count'];
            $items[] = [
                'label' => \sprintf('%d.%d', (int) $row['section_position'], (int) $row['item_position']),
                'stem' => $questionRevision instanceof QuestionRevision ? $this->stem($questionRevision) : '',
                'correctRate' => $this->presentation->percent($this->metrics->rate((string) $correct, $scored)),
                'blankRate' => $this->presentation->percent($this->metrics->rate((string) $blank, $scored)),
                'wrongOption' => $wrong[$revisionId->toRfc4122()] ?? null,
                'scored' => $scored,
                'correctRatio' => $scored > 0 ? $correct / $scored : null,
            ];
            if ($questionRevision instanceof QuestionRevision) {
                foreach ($this->alignments->findByRevision($questionRevision) as $alignment) {
                    if (!$alignment->isPrimary()) {
                        continue;
                    }
                    $outcome = $alignment->getLearningOutcome();
                    $key = $outcome->getId()->toRfc4122();
                    if (!isset($outcomeBuckets[$key])) {
                        $outcomeBuckets[$key] = [
                            'code' => $outcome->getCode(),
                            'description' => $outcome->getDescription(),
                            'correct' => 0,
                            'total' => 0,
                        ];
                    }
                    $outcomeBuckets[$key]['correct'] += $correct;
                    $outcomeBuckets[$key]['total'] += $scored;
                }
            }
        }

        $outcomes = [];
        foreach ($outcomeBuckets as $bucket) {
            $outcomes[] = [
                'code' => $bucket['code'],
                'description' => $bucket['description'],
                'percent' => $this->presentation->percent($this->metrics->rate((string) $bucket['correct'], $bucket['total'])),
                'correct' => $bucket['correct'],
                'total' => $bucket['total'],
            ];
        }
        usort($outcomes, static fn (array $a, array $b): int => strcmp($a['code'], $b['code']));

        $hardest = array_values(array_filter($items, static fn (array $item): bool => null !== $item['correctRatio']));
        usort($hardest, static fn (array $a, array $b): int => $a['correctRatio'] <=> $b['correctRatio']);

        return [
            'hardest' => \array_slice($hardest, 0, 3),
            'title' => $revision->getTitle(),
            'classroom' => null !== $classroom ? $classroom->getName() : '',
            'scored' => $scoredAttempts,
            'outcomes' => $outcomes,
            'items' => $items,
        ];
    }

    /**
     * @return array<string, string> revision rfc4122 => option label
     */
    private function mostWrongOptions(AssessmentDelivery $delivery): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT a.id AS attempt_id, a.user_id, ai.id AS item_id, s.question_revision_id,
                    ans.answer_ciphertext, ans.answer_nonce, ans.encryption_version
             FROM assessment_item_scores s
             INNER JOIN assessment_scoring_runs sr ON sr.id = s.scoring_run_id AND sr.status = :completed
             INNER JOIN (
                 SELECT attempt_id, MAX(run_number) AS max_run
                 FROM assessment_scoring_runs
                 WHERE delivery_id = :delivery AND status = :completed
                 GROUP BY attempt_id
             ) latest ON latest.attempt_id = sr.attempt_id AND latest.max_run = sr.run_number
             INNER JOIN assessment_attempts a ON a.id = s.attempt_id
             INNER JOIN assessment_attempt_items ai ON ai.id = s.attempt_item_id
             INNER JOIN assessment_attempt_answers ans ON ans.attempt_item_id = ai.id
             WHERE sr.delivery_id = :delivery AND s.outcome = :incorrect',
            [
                'delivery' => $delivery->getId()->toBinary(),
                'completed' => ScoringRunStatus::Completed->value,
                'incorrect' => ItemScoreOutcome::Incorrect->value,
            ],
        );

        /** @var array<string, array<string, int>> $counts */
        $counts = [];
        foreach ($rows as $row) {
            $revisionId = Uuid::fromBinary((string) $row['question_revision_id'])->toRfc4122();
            try {
                $payload = $this->encryptor->decrypt(
                    $this->binary($row['answer_ciphertext']),
                    $this->binary($row['answer_nonce']),
                    (int) $row['encryption_version'],
                    Uuid::fromBinary((string) $row['attempt_id'])->toRfc4122(),
                    Uuid::fromBinary((string) $row['item_id'])->toRfc4122(),
                    Uuid::fromBinary((string) $row['user_id'])->toRfc4122(),
                );
            } catch (\Throwable) {
                continue;
            }
            $selected = $payload['selectedStableKey'] ?? null;
            if (!\is_string($selected) || '' === $selected) {
                continue;
            }
            $counts[$revisionId][$selected] = ($counts[$revisionId][$selected] ?? 0) + 1;
        }

        $labels = [];
        foreach ($counts as $revisionId => $byKey) {
            arsort($byKey);
            $topKey = array_key_first($byKey);
            if (!\is_string($topKey)) {
                continue;
            }
            $revision = $this->entityManager->find(QuestionRevision::class, Uuid::fromString($revisionId));
            $labels[$revisionId] = $revision instanceof QuestionRevision
                ? $this->optionLabel($revision, $topKey).' ('.$byKey[$topKey].')'
                : $topKey;
        }

        return $labels;
    }

    private function optionLabel(QuestionRevision $revision, string $stableKey): string
    {
        foreach ($this->options->findByRevision($revision) as $option) {
            if ($option->getStableKey() === $stableKey) {
                return \chr(64 + max(1, $option->getPosition()));
            }
        }

        return $stableKey;
    }

    private function stem(QuestionRevision $revision): string
    {
        $blocks = $revision->getStemContent()['blocks'] ?? [];
        if (!\is_array($blocks)) {
            return '';
        }
        foreach ($blocks as $block) {
            if (\is_array($block) && isset($block['text']) && \is_string($block['text']) && '' !== trim($block['text'])) {
                $text = trim($block['text']);

                return mb_strlen($text) > 90 ? mb_substr($text, 0, 87).'…' : $text;
            }
        }

        return '';
    }

    private function binary(mixed $value): string
    {
        if (\is_resource($value)) {
            $read = stream_get_contents($value);

            return false === $read ? '' : $read;
        }

        return \is_string($value) ? $value : '';
    }
}
