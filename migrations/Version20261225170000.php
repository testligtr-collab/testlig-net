<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'M02 misafir denemesi: guest_exam_runs';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE guest_exam_runs (id BINARY(16) NOT NULL, token_hash VARCHAR(64) NOT NULL, answers JSON NOT NULL, item_count SMALLINT UNSIGNED NOT NULL, correct_count SMALLINT UNSIGNED DEFAULT NULL, started_at DATETIME NOT NULL, finished_at DATETIME DEFAULT NULL, claimed_at DATETIME DEFAULT NULL, claim_result VARCHAR(16) DEFAULT NULL, assessment_id BINARY(16) NOT NULL, revision_id BINARY(16) NOT NULL, claimed_by_id BINARY(16) DEFAULT NULL, UNIQUE INDEX UNIQ_CD1BBBC9B3BC57DA (token_hash), INDEX IDX_CD1BBBC9DD3DD5F1 (assessment_id), INDEX IDX_CD1BBBC91DFA7C8F (revision_id), INDEX IDX_CD1BBBC9F67E7A38 (claimed_by_id), INDEX idx_guest_exam_runs_started (started_at), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE guest_exam_runs ADD CONSTRAINT FK_CD1BBBC9DD3DD5F1 FOREIGN KEY (assessment_id) REFERENCES assessments (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE guest_exam_runs ADD CONSTRAINT FK_CD1BBBC91DFA7C8F FOREIGN KEY (revision_id) REFERENCES assessment_revisions (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE guest_exam_runs ADD CONSTRAINT FK_CD1BBBC9F67E7A38 FOREIGN KEY (claimed_by_id) REFERENCES users (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE guest_exam_runs');
    }
}
