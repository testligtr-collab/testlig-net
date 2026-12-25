<?php

declare(strict_types=1);

namespace App\Report;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * Hüseyin (24.12.2026): per-teacher platform content production for the payment plan.
 *
 * Only platform scope counts (institution content belongs to institutions). "Yazdı" = created in
 * the period; "yayına girdi" = the author's item got its first publication in the period;
 * "onayladı" = the person published someone else's item in the period.
 */
final class ContentProductionReport
{
    public const COLUMNS = [
        'questions_written' => 'Yazdığı soru',
        'questions_published' => 'Yayına giren sorusu',
        'tests_written' => 'Hazırladığı test',
        'tests_published' => 'Yayına giren testi',
        'contents_written' => 'Hazırladığı içerik',
        'contents_published' => 'Yayına giren içeriği',
        'questions_approved' => 'Onayladığı soru',
        'tests_approved' => 'Onayladığı test',
        'contents_approved' => 'Onayladığı içerik',
    ];

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @return list<array<string, mixed>> one row per person, sorted by name
     */
    public function rows(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $range = [$from->format('Y-m-d H:i:s'), $to->format('Y-m-d H:i:s')];
        $counts = [];
        $add = static function (string $metric, array $pairs) use (&$counts): void {
            foreach ($pairs as $pair) {
                $id = (string) $pair['uid'];
                $counts[$id][$metric] = (int) $pair['n'];
            }
        };
        foreach (['questions' => 'questions', 'tests' => 'assessments', 'contents' => 'learning_contents'] as $key => $table) {
            $add($key.'_written', $this->connection->fetchAllAssociative(
                "SELECT created_by_id AS uid, COUNT(*) AS n FROM {$table} WHERE scope = 'platform' AND created_at BETWEEN ? AND ? GROUP BY created_by_id",
                $range,
            ));
            $add($key.'_published', $this->connection->fetchAllAssociative(
                "SELECT created_by_id AS uid, COUNT(*) AS n FROM {$table} WHERE scope = 'platform' AND published_at BETWEEN ? AND ? GROUP BY created_by_id",
                $range,
            ));
        }
        $add('tests_approved', $this->connection->fetchAllAssociative(
            "SELECT p.published_by_id AS uid, COUNT(DISTINCT p.assessment_id) AS n FROM assessment_publications p JOIN assessments a ON a.id = p.assessment_id
             WHERE a.scope = 'platform' AND p.published_by_id <> a.created_by_id AND p.published_at BETWEEN ? AND ? GROUP BY p.published_by_id",
            $range,
        ));
        $add('contents_approved', $this->connection->fetchAllAssociative(
            "SELECT p.published_by_id AS uid, COUNT(DISTINCT p.content_id) AS n FROM learning_content_publications p JOIN learning_contents c ON c.id = p.content_id
             WHERE c.scope = 'platform' AND p.published_by_id <> c.created_by_id AND p.published_at BETWEEN ? AND ? GROUP BY p.published_by_id",
            $range,
        ));
        // Questions have no publisher column; the publish audit event names the publisher.
        $events = $this->connection->fetchAllAssociative(
            "SELECT e.actor_user_id AS uid, JSON_UNQUOTE(JSON_EXTRACT(e.metadata, '$.question_id')) AS qid FROM security_audit_events e
             WHERE e.action = 'question_published' AND e.outcome = 'success' AND e.actor_user_id IS NOT NULL AND e.occurred_at BETWEEN ? AND ?",
            $range,
        );
        $approved = [];
        $ids = [];
        foreach ($events as $event) {
            if (Uuid::isValid((string) $event['qid'])) {
                $ids[(string) $event['qid']] = Uuid::fromString((string) $event['qid'])->toBinary();
            }
        }
        $authors = [];
        if ([] !== $ids) {
            foreach ($this->connection->fetchAllAssociative(
                "SELECT id, created_by_id FROM questions WHERE scope = 'platform' AND id IN (?)",
                [array_values($ids)],
                [ArrayParameterType::BINARY],
            ) as $question) {
                $authors[Uuid::fromBinary((string) $question['id'])->toRfc4122()] = (string) $question['created_by_id'];
            }
        }
        foreach ($events as $event) {
            $qid = (string) $event['qid'];
            if (!isset($authors[$qid]) || $authors[$qid] === (string) $event['uid']) {
                continue;
            }
            $approved[(string) $event['uid']][$qid] = true;
        }
        foreach ($approved as $uid => $questions) {
            $counts[$uid]['questions_approved'] = \count($questions);
        }
        if ([] === $counts) {
            return [];
        }

        $users = $this->connection->fetchAllAssociative(
            'SELECT id, first_name, last_name, email, global_roles FROM users WHERE id IN (?)',
            [array_keys($counts)],
            [ArrayParameterType::BINARY],
        );
        $rows = [];
        foreach ($users as $user) {
            $roles = json_decode((string) $user['global_roles'], true);
            $row = [
                'name' => trim($user['first_name'].' '.$user['last_name']),
                'email' => (string) $user['email'],
                'role' => self::roleLabel(\is_array($roles) ? $roles : []),
            ];
            foreach (array_keys(self::COLUMNS) as $metric) {
                $row[$metric] = $counts[(string) $user['id']][$metric] ?? 0;
            }
            $rows[] = $row;
        }
        usort($rows, static fn (array $a, array $b): int => strcmp((string) $a['name'], (string) $b['name']));

        return $rows;
    }

    /**
     * @param array<mixed> $roles
     */
    private static function roleLabel(array $roles): string
    {
        foreach (['ROLE_SUPER_ADMIN' => 'Süper admin', 'ROLE_ADMIN' => 'Admin', 'ROLE_HEAD_TEACHER' => 'Baş öğretmen', 'ROLE_EXPERT_TEACHER' => 'Uzman öğretmen', 'ROLE_MODERATOR' => 'Moderatör', 'ROLE_TEACHER' => 'Öğretmen'] as $role => $label) {
            if (\in_array($role, $roles, true)) {
                return $label;
            }
        }

        return 'Diğer';
    }
}
