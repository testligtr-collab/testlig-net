<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Assert;

/**
 * Test-only cleanup for M23 Q&A tables (answers before questions because of RESTRICT FK).
 */
final class QnaDbCleanup
{
    public static function deleteAll(Connection $connection): void
    {
        $schema = $connection->createSchemaManager();
        if ($schema->tablesExist(['user_notifications'])) {
            $connection->executeStatement("DELETE FROM user_notifications WHERE type = 'qna_answered'");
        }
        foreach ([
            'qna_content_reports',
            'qna_public_publications',
            'qna_answers',
            'qna_questions',
            'qna_expert_subject_active_guards',
            'qna_expert_subject_assignments',
        ] as $table) {
            if ($schema->tablesExist([$table])) {
                $connection->executeStatement('DELETE FROM '.$table);
            }
        }
        self::assertEmpty($connection);
    }

    public static function assertEmpty(Connection $connection): void
    {
        $schema = $connection->createSchemaManager();
        foreach ([
            'qna_content_reports',
            'qna_public_publications',
            'qna_answers',
            'qna_questions',
            'qna_expert_subject_active_guards',
            'qna_expert_subject_assignments',
        ] as $table) {
            if (!$schema->tablesExist([$table])) {
                continue;
            }
            $count = (int) $connection->fetchOne('SELECT COUNT(*) FROM '.$table);
            Assert::assertSame(0, $count, \sprintf('Expected %s empty after Q&A cleanup.', $table));
        }
    }
}
