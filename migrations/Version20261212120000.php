<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M32-platform-settings: single-row platform settings (maintenance mode and site banner).
 *
 * Intentionally inserts NO default row: a missing row means maintenance off and no banner.
 */
final class Version20261212120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create platform_settings table for M32 maintenance mode and site-wide banner.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE platform_settings (
            id BINARY(16) NOT NULL,
            settings_key VARCHAR(32) NOT NULL,
            maintenance_enabled TINYINT(1) DEFAULT 0 NOT NULL,
            maintenance_message VARCHAR(300) DEFAULT \'\' NOT NULL,
            banner_enabled TINYINT(1) DEFAULT 0 NOT NULL,
            banner_text VARCHAR(160) DEFAULT \'\' NOT NULL,
            banner_tone VARCHAR(16) DEFAULT \'info\' NOT NULL,
            banner_link_page_id BINARY(16) DEFAULT NULL,
            banner_starts_at DATETIME DEFAULT NULL,
            banner_ends_at DATETIME DEFAULT NULL,
            version INT UNSIGNED DEFAULT 0 NOT NULL,
            updated_by_id BINARY(16) DEFAULT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE INDEX uniq_platform_settings_key (settings_key),
            INDEX idx_platform_settings_banner_page (banner_link_page_id),
            INDEX idx_platform_settings_updated_by (updated_by_id),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');

        $this->addSql('ALTER TABLE platform_settings ADD CONSTRAINT FK_PLATFORM_SETTINGS_BANNER_PAGE FOREIGN KEY (banner_link_page_id) REFERENCES site_pages (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE platform_settings ADD CONSTRAINT FK_PLATFORM_SETTINGS_UPDATED_BY FOREIGN KEY (updated_by_id) REFERENCES users (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE platform_settings DROP FOREIGN KEY FK_PLATFORM_SETTINGS_BANNER_PAGE');
        $this->addSql('ALTER TABLE platform_settings DROP FOREIGN KEY FK_PLATFORM_SETTINGS_UPDATED_BY');
        $this->addSql('DROP TABLE platform_settings');
    }
}
