<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Görev 86 PR B: theme occurrences of official TYMM outcomes.
 */
final class Version20261224010000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create curriculum_outcome_theme_links for official outcome theme occurrences';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE curriculum_outcome_theme_links (id BINARY(16) NOT NULL, official_code VARCHAR(64) NOT NULL, position INT NOT NULL, components JSON NOT NULL, created_at DATETIME NOT NULL, outcome_id BINARY(16) NOT NULL, unit_id BINARY(16) NOT NULL, curriculum_program_id BINARY(16) NOT NULL, INDEX IDX_AC0490E2E6EE6D63 (outcome_id), INDEX IDX_AC0490E2F8BD700D (unit_id), INDEX idx_cotl_program (curriculum_program_id), UNIQUE INDEX uniq_cotl_outcome_unit (outcome_id, unit_id), UNIQUE INDEX uniq_cotl_unit_position (unit_id, position), INDEX IDX_AC0490E2E6EE6D63CBC68800 (outcome_id, curriculum_program_id), INDEX IDX_AC0490E2F8BD700DCBC68800 (unit_id, curriculum_program_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE curriculum_outcome_theme_links ADD CONSTRAINT FK_AC0490E2E6EE6D63 FOREIGN KEY (outcome_id) REFERENCES curriculum_learning_outcomes (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE curriculum_outcome_theme_links ADD CONSTRAINT FK_AC0490E2F8BD700D FOREIGN KEY (unit_id) REFERENCES curriculum_units (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE curriculum_outcome_theme_links ADD CONSTRAINT FK_AC0490E2CBC68800 FOREIGN KEY (curriculum_program_id) REFERENCES curriculum_programs (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE curriculum_outcome_theme_links ADD CONSTRAINT FK_COTL_OUTCOME_PROGRAM FOREIGN KEY (outcome_id, curriculum_program_id) REFERENCES curriculum_learning_outcomes (id, curriculum_program_id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE curriculum_outcome_theme_links ADD CONSTRAINT FK_COTL_UNIT_PROGRAM FOREIGN KEY (unit_id, curriculum_program_id) REFERENCES curriculum_units (id, curriculum_program_id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE curriculum_outcome_theme_links DROP FOREIGN KEY FK_COTL_UNIT_PROGRAM');
        $this->addSql('ALTER TABLE curriculum_outcome_theme_links DROP FOREIGN KEY FK_COTL_OUTCOME_PROGRAM');
        $this->addSql('ALTER TABLE curriculum_outcome_theme_links DROP FOREIGN KEY FK_AC0490E2CBC68800');
        $this->addSql('ALTER TABLE curriculum_outcome_theme_links DROP FOREIGN KEY FK_AC0490E2F8BD700D');
        $this->addSql('ALTER TABLE curriculum_outcome_theme_links DROP FOREIGN KEY FK_AC0490E2E6EE6D63');
        $this->addSql('DROP TABLE curriculum_outcome_theme_links');
    }
}
