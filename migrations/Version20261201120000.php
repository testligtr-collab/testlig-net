<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M29-cms: persisted ordering and visibility configuration for public homepage sections.
 *
 * Intentionally inserts NO default rows so initial deploys preserve the code-defined layout verbatim.
 */
final class Version20261201120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create homepage_section_layouts table for M29-cms homepage section ordering and visibility.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE homepage_section_layouts (
            id BINARY(16) NOT NULL,
            layout_key VARCHAR(32) NOT NULL,
            sections_config JSON NOT NULL,
            version INT UNSIGNED DEFAULT 0 NOT NULL,
            updated_by_id BINARY(16) DEFAULT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE INDEX uniq_homepage_section_layout_key (layout_key),
            INDEX idx_homepage_section_layout_updated_by (updated_by_id),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');

        $this->addSql('ALTER TABLE homepage_section_layouts ADD CONSTRAINT FK_HOMEPAGE_SECTION_LAYOUT_UPDATED_BY FOREIGN KEY (updated_by_id) REFERENCES users (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE homepage_section_layouts DROP FOREIGN KEY FK_HOMEPAGE_SECTION_LAYOUT_UPDATED_BY');
        $this->addSql('DROP TABLE homepage_section_layouts');
    }
}
