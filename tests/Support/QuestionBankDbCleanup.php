<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Assert;

/**
 * Test-only cleanup for question-bank and related fixtures.
 *
 * Does not bypass MariaDB append-only DELETE triggers. Immutable child rows are
 * removed only via ON DELETE CASCADE from parent `questions` (MariaDB does not
 * fire child DELETE triggers for FK cascading actions).
 */
final class QuestionBankDbCleanup
{
    /**
     * @param list<string> $tablesAfterQuestions FK-safe delete order for non-question tables
     */
    public static function deleteTables(Connection $connection, array $tablesAfterQuestions = []): void
    {
        $schema = $connection->createSchemaManager();

        // Stage 2.22.5 parent–student / invitation rows RESTRICT users — purge first.
        ParentStudentLinkDbCleanup::deleteAll($connection);

        // Access packages/licenses reference users, memberships, LC, and assessments.
        AccessEntitlementDbCleanup::deleteAll($connection);

        // Assessment graph must go before questions/users (RESTRICT FKs on authors).
        AssessmentDbCleanup::deleteAssessments($connection);

        // Learning content graph before questions/curriculum (RESTRICT FKs on outcomes/media).
        LearningContentDbCleanup::deleteLearningContents($connection);

        // Teacher invites RESTRICT institutions and users. Remove them before those deletes.
        foreach (['institution_student_invite_pending_guards', 'institution_student_invitations', 'institution_teacher_invite_pending_guards', 'institution_teacher_invitations'] as $inviteTable) {
            if ($schema->tablesExist([$inviteTable])) {
                $connection->executeStatement('DELETE FROM '.$inviteTable);
            }
        }

        // Parent cascade clears revisions/options/answer_keys/alignments/guards.
        if ($schema->tablesExist(['questions'])) {
            $connection->executeStatement('DELETE FROM questions');
        }

        // In-app notifications RESTRICT their recipient; announcements, teacher notes and badges
        // now notify students and teachers, so purging users clears every notification first.
        if (\in_array('users', $tablesAfterQuestions, true) && $schema->tablesExist(['user_notifications'])) {
            $connection->executeStatement('DELETE FROM user_notifications');
        }

        // Teacher profiles RESTRICT subjects. Fixture profiles must go before subject deletes.
        if (\in_array('subjects', $tablesAfterQuestions, true) || \in_array('users', $tablesAfterQuestions, true)) {
            if ($schema->tablesExist(['teacher_professional_profile_subjects'])) {
                $connection->executeStatement('DELETE FROM teacher_professional_profile_subjects');
            }
            if ($schema->tablesExist(['teacher_professional_profiles'])) {
                $connection->executeStatement('DELETE FROM teacher_professional_profiles');
            }
        }

        foreach ($tablesAfterQuestions as $table) {
            if ('questions' === $table
                || str_starts_with($table, 'question_revision')
                || 'question_answer_keys' === $table
                || 'question_revision_primary_alignment_guards' === $table) {
                continue;
            }
            if ('institutions' === $table && $schema->tablesExist(['institution_branches'])) {
                $connection->executeStatement('DELETE FROM institution_branches');
            }
            if ($schema->tablesExist([$table])) {
                $connection->executeStatement('DELETE FROM '.$table);
            }
        }

        self::assertImmutableQuestionTablesEmpty($connection);
    }

    public static function assertImmutableQuestionTablesEmpty(Connection $connection): void
    {
        $schema = $connection->createSchemaManager();
        foreach ([
            'question_revision_primary_alignment_guards',
            'question_revision_alignments',
            'question_answer_keys',
            'question_revision_options',
            'question_revisions',
            'questions',
        ] as $table) {
            if (!$schema->tablesExist([$table])) {
                continue;
            }
            $count = (int) $connection->fetchOne('SELECT COUNT(*) FROM '.$table);
            Assert::assertSame(0, $count, \sprintf('Expected %s empty after cascade cleanup.', $table));
        }
    }
}
