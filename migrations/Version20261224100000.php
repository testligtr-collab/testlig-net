<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Görev 83: students report a question they saw in a finished test.
 */
final class Version20261224100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add question_reports';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE question_reports (id BINARY(16) NOT NULL, reason VARCHAR(32) NOT NULL, note VARCHAR(500) DEFAULT NULL, status VARCHAR(16) NOT NULL, created_at DATETIME NOT NULL, closed_at DATETIME DEFAULT NULL, question_id BINARY(16) NOT NULL, question_revision_id BINARY(16) NOT NULL, reporter_id BINARY(16) NOT NULL, closed_by_id BINARY(16) DEFAULT NULL, INDEX IDX_FFC372581E27F6BF (question_id), INDEX idx_question_report_status_created (status, created_at), INDEX idx_question_report_reporter (reporter_id), INDEX idx_question_report_revision (question_revision_id), INDEX idx_question_report_closed_by (closed_by_id), UNIQUE INDEX uniq_question_report_reporter (question_id, reporter_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE question_reports ADD CONSTRAINT FK_FFC372581E27F6BF FOREIGN KEY (question_id) REFERENCES questions (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE question_reports ADD CONSTRAINT FK_FFC37258FEFEA302 FOREIGN KEY (question_revision_id) REFERENCES question_revisions (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE question_reports ADD CONSTRAINT FK_FFC37258E1CFE6F5 FOREIGN KEY (reporter_id) REFERENCES users (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE question_reports ADD CONSTRAINT FK_FFC37258E1FA7797 FOREIGN KEY (closed_by_id) REFERENCES users (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE question_reports');
    }
}
