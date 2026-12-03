<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M29-cms: persisted slide configuration for the public homepage hero.
 *
 * Intentionally inserts NO default rows so initial deploys preserve the
 * code-defined default hero verbatim; resetting deletes the row again.
 */
final class Version20261203120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create hero_slide_layouts table for M29-cms homepage hero slider management.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE hero_slide_layouts (
            id BINARY(16) NOT NULL,
            layout_key VARCHAR(32) NOT NULL,
            slides_config JSON NOT NULL,
            version INT UNSIGNED DEFAULT 0 NOT NULL,
            updated_by_id BINARY(16) DEFAULT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE INDEX uniq_hero_slide_layout_key (layout_key),
            INDEX idx_hero_slide_layout_updated_by (updated_by_id),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');

        $this->addSql('ALTER TABLE hero_slide_layouts ADD CONSTRAINT FK_HERO_SLIDE_LAYOUT_UPDATED_BY FOREIGN KEY (updated_by_id) REFERENCES users (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE hero_slide_layouts DROP FOREIGN KEY FK_HERO_SLIDE_LAYOUT_UPDATED_BY');
        $this->addSql('DROP TABLE hero_slide_layouts');
    }
}
