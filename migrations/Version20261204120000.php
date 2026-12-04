<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M29-cms: persisted public contact/support channel settings.
 *
 * Intentionally inserts NO default rows so initial deploys keep today's empty
 * visitor contact state; resetting deletes the row again.
 */
final class Version20261204120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create contact_support_settings table for M29-cms contact and support channels.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE contact_support_settings (
            id BINARY(16) NOT NULL,
            settings_key VARCHAR(32) NOT NULL,
            contact_config JSON NOT NULL,
            version INT UNSIGNED DEFAULT 0 NOT NULL,
            updated_by_id BINARY(16) DEFAULT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE INDEX uniq_contact_support_settings_key (settings_key),
            INDEX idx_contact_support_settings_updated_by (updated_by_id),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');

        $this->addSql('ALTER TABLE contact_support_settings ADD CONSTRAINT FK_CONTACT_SUPPORT_SETTINGS_UPDATED_BY FOREIGN KEY (updated_by_id) REFERENCES users (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE contact_support_settings DROP FOREIGN KEY FK_CONTACT_SUPPORT_SETTINGS_UPDATED_BY');
        $this->addSql('DROP TABLE contact_support_settings');
    }
}
