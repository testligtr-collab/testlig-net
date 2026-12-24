<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Görev 84 PR A: per-student learning outcome mastery projection.
 */
final class Version20261224080000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create outcome_mastery_snapshots';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE outcome_mastery_snapshots (outcome_key VARCHAR(40) NOT NULL, correct_count INT NOT NULL, total_count INT NOT NULL, awarded_points NUMERIC(12, 2) NOT NULL, maximum_points NUMERIC(12, 2) NOT NULL, last_attempt_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, user_id BINARY(16) NOT NULL, subject_id BINARY(16) NOT NULL, learning_outcome_id BINARY(16) DEFAULT NULL, INDEX IDX_1C9665AAA76ED395 (user_id), INDEX idx_oms_outcome (learning_outcome_id), INDEX idx_oms_subject (subject_id), PRIMARY KEY (user_id, outcome_key)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE outcome_mastery_snapshots ADD CONSTRAINT FK_1C9665AAA76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE outcome_mastery_snapshots ADD CONSTRAINT FK_1C9665AA23EDC87 FOREIGN KEY (subject_id) REFERENCES subjects (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE outcome_mastery_snapshots ADD CONSTRAINT FK_1C9665AA35C2B2D5 FOREIGN KEY (learning_outcome_id) REFERENCES curriculum_learning_outcomes (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE outcome_mastery_snapshots');
    }
}
