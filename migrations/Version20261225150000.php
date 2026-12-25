<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M01 deneme üyeliği: single settings row (off by default).
 */
final class Version20261225150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create trial_settings';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE trial_settings (settings_key VARCHAR(16) NOT NULL, enabled TINYINT DEFAULT 0 NOT NULL, days SMALLINT DEFAULT 7 NOT NULL, updated_at DATETIME DEFAULT NULL, package_id BINARY(16) DEFAULT NULL, configured_by_id BINARY(16) DEFAULT NULL, INDEX IDX_3A2686C2F44CABFF (package_id), INDEX IDX_3A2686C2771AF0CB (configured_by_id), PRIMARY KEY (settings_key)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE trial_settings ADD CONSTRAINT FK_3A2686C2F44CABFF FOREIGN KEY (package_id) REFERENCES access_packages (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE trial_settings ADD CONSTRAINT FK_3A2686C2771AF0CB FOREIGN KEY (configured_by_id) REFERENCES users (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE trial_settings');
    }
}
