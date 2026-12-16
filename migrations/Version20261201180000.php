<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M29-cms: persisted ordering and visibility configuration for public header menu and footer groups.
 *
 * Intentionally inserts NO default rows so initial deploys preserve code-defined shell defaults verbatim.
 */
final class Version20261201180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create menu_footer_layouts table for M29-cms public menu and footer management.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE menu_footer_layouts (
            id BINARY(16) NOT NULL,
            layout_key VARCHAR(32) NOT NULL,
            layout_config JSON NOT NULL,
            version INT UNSIGNED DEFAULT 0 NOT NULL,
            updated_by_id BINARY(16) DEFAULT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE INDEX uniq_menu_footer_layout_key (layout_key),
            INDEX idx_menu_footer_layout_updated_by (updated_by_id),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');

        $this->addSql('ALTER TABLE menu_footer_layouts ADD CONSTRAINT FK_MENU_FOOTER_LAYOUT_UPDATED_BY FOREIGN KEY (updated_by_id) REFERENCES users (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE menu_footer_layouts DROP FOREIGN KEY FK_MENU_FOOTER_LAYOUT_UPDATED_BY');
        $this->addSql('DROP TABLE menu_footer_layouts');
    }
}
