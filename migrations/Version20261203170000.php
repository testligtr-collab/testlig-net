<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M28-seo: persisted SEO/social metadata overrides for the public homepage.
 *
 * Intentionally inserts NO default rows so initial deploys preserve today's
 * homepage metadata verbatim; resetting deletes the row again.
 */
final class Version20261203170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create homepage_seo_settings table for M28-seo homepage SEO management.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE homepage_seo_settings (
            id BINARY(16) NOT NULL,
            settings_key VARCHAR(32) NOT NULL,
            seo_config JSON NOT NULL,
            version INT UNSIGNED DEFAULT 0 NOT NULL,
            updated_by_id BINARY(16) DEFAULT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE INDEX uniq_homepage_seo_settings_key (settings_key),
            INDEX idx_homepage_seo_settings_updated_by (updated_by_id),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');

        $this->addSql('ALTER TABLE homepage_seo_settings ADD CONSTRAINT FK_HOMEPAGE_SEO_SETTINGS_UPDATED_BY FOREIGN KEY (updated_by_id) REFERENCES users (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE homepage_seo_settings DROP FOREIGN KEY FK_HOMEPAGE_SEO_SETTINGS_UPDATED_BY');
        $this->addSql('DROP TABLE homepage_seo_settings');
    }
}
