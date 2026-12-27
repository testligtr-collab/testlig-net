<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M23-qna: user complaints about Q&A questions and answers, with a SuperAdmin queue.
 */
final class Version20261226210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create qna_content_reports';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE qna_content_reports (id BINARY(16) NOT NULL, question_id BINARY(16) NOT NULL, answer_id BINARY(16) DEFAULT NULL, reporter_id BINARY(16) NOT NULL, target VARCHAR(16) NOT NULL, reason VARCHAR(32) NOT NULL, note VARCHAR(500) DEFAULT NULL, status VARCHAR(16) NOT NULL, created_at DATETIME NOT NULL, closed_at DATETIME DEFAULT NULL, closed_by_id BINARY(16) DEFAULT NULL, INDEX idx_qna_report_status_created (status, created_at, id), INDEX idx_qna_report_question (question_id), INDEX idx_qna_report_answer (answer_id), INDEX idx_qna_report_reporter (reporter_id), INDEX idx_qna_report_closed_by (closed_by_id), UNIQUE INDEX uniq_qna_report_reporter_target (reporter_id, question_id, target), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE qna_content_reports ADD CONSTRAINT FK_QNA_REPORT_QUESTION FOREIGN KEY (question_id) REFERENCES qna_questions (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE qna_content_reports ADD CONSTRAINT FK_QNA_REPORT_ANSWER FOREIGN KEY (answer_id) REFERENCES qna_answers (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE qna_content_reports ADD CONSTRAINT FK_QNA_REPORT_REPORTER FOREIGN KEY (reporter_id) REFERENCES users (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE qna_content_reports ADD CONSTRAINT FK_QNA_REPORT_CLOSED_BY FOREIGN KEY (closed_by_id) REFERENCES users (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE qna_content_reports DROP FOREIGN KEY FK_QNA_REPORT_QUESTION');
        $this->addSql('ALTER TABLE qna_content_reports DROP FOREIGN KEY FK_QNA_REPORT_ANSWER');
        $this->addSql('ALTER TABLE qna_content_reports DROP FOREIGN KEY FK_QNA_REPORT_REPORTER');
        $this->addSql('ALTER TABLE qna_content_reports DROP FOREIGN KEY FK_QNA_REPORT_CLOSED_BY');
        $this->addSql('DROP TABLE qna_content_reports');
    }
}
