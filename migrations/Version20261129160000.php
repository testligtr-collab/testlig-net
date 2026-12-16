<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M23 Q&A expert–subject assignment scope and concurrency guard tables.
 */
final class Version20261129160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add qna_expert_subject_assignments and qna_expert_subject_active_guards tables for M23 Q&A expert scope.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE qna_expert_subject_assignments (
            id BINARY(16) NOT NULL,
            expert_id BINARY(16) NOT NULL,
            canonical_subject_id BINARY(16) NOT NULL,
            status VARCHAR(32) NOT NULL,
            assigned_by_id BINARY(16) NOT NULL,
            assigned_at DATETIME NOT NULL,
            revoked_by_id BINARY(16) DEFAULT NULL,
            revoked_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            INDEX idx_qna_exp_subj_expert_status (expert_id, status),
            INDEX idx_qna_exp_subj_subject_status (canonical_subject_id, status),
            INDEX idx_qna_exp_subj_assigned_by (assigned_by_id),
            INDEX idx_qna_exp_subj_revoked_by (revoked_by_id),
            INDEX idx_qna_exp_subj_assigned_at (assigned_at, id),
            PRIMARY KEY (id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE qna_expert_subject_assignments ADD CONSTRAINT FK_QNA_EXP_SUBJ_EXPERT FOREIGN KEY (expert_id) REFERENCES users (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE qna_expert_subject_assignments ADD CONSTRAINT FK_QNA_EXP_SUBJ_SUBJECT FOREIGN KEY (canonical_subject_id) REFERENCES subjects (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE qna_expert_subject_assignments ADD CONSTRAINT FK_QNA_EXP_SUBJ_ASSIGNED_BY FOREIGN KEY (assigned_by_id) REFERENCES users (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE qna_expert_subject_assignments ADD CONSTRAINT FK_QNA_EXP_SUBJ_REVOKED_BY FOREIGN KEY (revoked_by_id) REFERENCES users (id) ON DELETE RESTRICT');

        $this->addSql('CREATE TABLE qna_expert_subject_active_guards (
            expert_id BINARY(16) NOT NULL,
            canonical_subject_id BINARY(16) NOT NULL,
            assignment_id BINARY(16) NOT NULL,
            INDEX idx_qna_exp_guard_subject (canonical_subject_id),
            UNIQUE INDEX uniq_qna_exp_guard_assignment (assignment_id),
            PRIMARY KEY (expert_id, canonical_subject_id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE qna_expert_subject_active_guards ADD CONSTRAINT FK_QNA_EXP_GUARD_EXPERT FOREIGN KEY (expert_id) REFERENCES users (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE qna_expert_subject_active_guards ADD CONSTRAINT FK_QNA_EXP_GUARD_SUBJECT FOREIGN KEY (canonical_subject_id) REFERENCES subjects (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE qna_expert_subject_active_guards ADD CONSTRAINT FK_QNA_EXP_GUARD_ASSIGNMENT FOREIGN KEY (assignment_id) REFERENCES qna_expert_subject_assignments (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE qna_expert_subject_active_guards DROP FOREIGN KEY FK_QNA_EXP_GUARD_EXPERT');
        $this->addSql('ALTER TABLE qna_expert_subject_active_guards DROP FOREIGN KEY FK_QNA_EXP_GUARD_SUBJECT');
        $this->addSql('ALTER TABLE qna_expert_subject_active_guards DROP FOREIGN KEY FK_QNA_EXP_GUARD_ASSIGNMENT');
        $this->addSql('DROP TABLE qna_expert_subject_active_guards');

        $this->addSql('ALTER TABLE qna_expert_subject_assignments DROP FOREIGN KEY FK_QNA_EXP_SUBJ_EXPERT');
        $this->addSql('ALTER TABLE qna_expert_subject_assignments DROP FOREIGN KEY FK_QNA_EXP_SUBJ_SUBJECT');
        $this->addSql('ALTER TABLE qna_expert_subject_assignments DROP FOREIGN KEY FK_QNA_EXP_SUBJ_ASSIGNED_BY');
        $this->addSql('ALTER TABLE qna_expert_subject_assignments DROP FOREIGN KEY FK_QNA_EXP_SUBJ_REVOKED_BY');
        $this->addSql('DROP TABLE qna_expert_subject_assignments');
    }
}
