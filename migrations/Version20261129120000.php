<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M23 Q&A V1 schema: platform-scoped student questions and single-answer expert responses.
 */
final class Version20261129120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add qna_questions and qna_answers tables for M23 Q&A V1.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE qna_questions (
            id BINARY(16) NOT NULL,
            student_id BINARY(16) NOT NULL,
            catalog_topic_id BINARY(16) NOT NULL,
            catalog_unit_id BINARY(16) NOT NULL,
            catalog_subject_id BINARY(16) NOT NULL,
            canonical_subject_id BINARY(16) NOT NULL,
            grade_level INT NOT NULL,
            scope VARCHAR(32) NOT NULL,
            status VARCHAR(32) NOT NULL,
            question_text TEXT NOT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            answered_at DATETIME DEFAULT NULL,
            INDEX idx_qna_q_student_created (student_id, created_at, id),
            INDEX idx_qna_q_scope_status_subj_created (scope, status, canonical_subject_id, created_at, id),
            INDEX idx_qna_q_status_created (status, created_at, id),
            INDEX idx_qna_q_canonical_subject (canonical_subject_id),
            INDEX idx_qna_q_topic (catalog_topic_id),
            INDEX idx_qna_q_unit (catalog_unit_id),
            INDEX idx_qna_q_subject (catalog_subject_id),
            PRIMARY KEY (id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE qna_questions ADD CONSTRAINT FK_QNA_Q_STUDENT FOREIGN KEY (student_id) REFERENCES users (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE qna_questions ADD CONSTRAINT FK_QNA_Q_TOPIC FOREIGN KEY (catalog_topic_id) REFERENCES catalog_topics (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE qna_questions ADD CONSTRAINT FK_QNA_Q_UNIT FOREIGN KEY (catalog_unit_id) REFERENCES catalog_units (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE qna_questions ADD CONSTRAINT FK_QNA_Q_SUBJECT FOREIGN KEY (catalog_subject_id) REFERENCES catalog_subjects (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE qna_questions ADD CONSTRAINT FK_QNA_Q_CANONICAL_SUBJECT FOREIGN KEY (canonical_subject_id) REFERENCES subjects (id) ON DELETE RESTRICT');

        $this->addSql('CREATE TABLE qna_answers (
            id BINARY(16) NOT NULL,
            question_id BINARY(16) NOT NULL,
            answered_by_id BINARY(16) NOT NULL,
            answer_text TEXT NOT NULL,
            created_at DATETIME NOT NULL,
            UNIQUE INDEX uniq_qna_answer_question (question_id),
            INDEX idx_qna_a_answered_by_created (answered_by_id, created_at),
            PRIMARY KEY (id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE qna_answers ADD CONSTRAINT FK_QNA_A_QUESTION FOREIGN KEY (question_id) REFERENCES qna_questions (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE qna_answers ADD CONSTRAINT FK_QNA_A_ANSWERED_BY FOREIGN KEY (answered_by_id) REFERENCES users (id) ON DELETE RESTRICT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE qna_answers DROP FOREIGN KEY FK_QNA_A_QUESTION');
        $this->addSql('ALTER TABLE qna_answers DROP FOREIGN KEY FK_QNA_A_ANSWERED_BY');
        $this->addSql('DROP TABLE qna_answers');

        $this->addSql('ALTER TABLE qna_questions DROP FOREIGN KEY FK_QNA_Q_STUDENT');
        $this->addSql('ALTER TABLE qna_questions DROP FOREIGN KEY FK_QNA_Q_TOPIC');
        $this->addSql('ALTER TABLE qna_questions DROP FOREIGN KEY FK_QNA_Q_UNIT');
        $this->addSql('ALTER TABLE qna_questions DROP FOREIGN KEY FK_QNA_Q_SUBJECT');
        $this->addSql('ALTER TABLE qna_questions DROP FOREIGN KEY FK_QNA_Q_CANONICAL_SUBJECT');
        $this->addSql('DROP TABLE qna_questions');
    }
}
