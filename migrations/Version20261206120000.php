<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M26-support: one-way user feedback with new / reviewed / spam moderation.
 *
 * Separate table on purpose; support_tickets is not altered. Inserts no rows.
 * UNIQUE(owner_id, request_token) makes a retried create form return the existing entry.
 */
final class Version20261206120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create feedback_submissions table for M26-support feedback and spam moderation.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE feedback_submissions (
            id BINARY(16) NOT NULL,
            owner_id BINARY(16) NOT NULL,
            request_token VARCHAR(36) NOT NULL,
            type VARCHAR(32) NOT NULL,
            subject VARCHAR(120) NOT NULL,
            body TEXT NOT NULL,
            status VARCHAR(32) NOT NULL,
            status_before_spam VARCHAR(32) DEFAULT NULL,
            version INT UNSIGNED DEFAULT 0 NOT NULL,
            created_at DATETIME NOT NULL,
            reviewed_at DATETIME DEFAULT NULL,
            reviewed_by_id BINARY(16) DEFAULT NULL,
            spam_marked_at DATETIME DEFAULT NULL,
            UNIQUE INDEX uniq_feedback_submission_owner_token (owner_id, request_token),
            INDEX idx_feedback_submission_owner_created (owner_id, created_at, id),
            INDEX idx_feedback_submission_status_created (status, created_at, id),
            INDEX idx_feedback_submission_reviewed_by (reviewed_by_id),
            PRIMARY KEY (id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE feedback_submissions ADD CONSTRAINT FK_FEEDBACK_SUBMISSION_OWNER FOREIGN KEY (owner_id) REFERENCES users (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE feedback_submissions ADD CONSTRAINT FK_FEEDBACK_SUBMISSION_REVIEWED_BY FOREIGN KEY (reviewed_by_id) REFERENCES users (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE feedback_submissions DROP FOREIGN KEY FK_FEEDBACK_SUBMISSION_OWNER');
        $this->addSql('ALTER TABLE feedback_submissions DROP FOREIGN KEY FK_FEEDBACK_SUBMISSION_REVIEWED_BY');
        $this->addSql('DROP TABLE feedback_submissions');
    }
}
