<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Faz 4: new-file storage choice on platform_settings, plus last connection-test results.
 *
 * NULL upload_storage_provider keeps the existing environment choice, so deploy does not
 * move new files until a SuperAdmin saves a tested provider.
 */
final class Version20261217120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add platform_settings.upload_storage_provider and storage_connection_probes.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE platform_settings ADD upload_storage_provider VARCHAR(16) DEFAULT NULL');
        $this->addSql('CREATE TABLE storage_connection_probes (provider VARCHAR(16) NOT NULL, succeeded TINYINT(1) NOT NULL, tested_at DATETIME NOT NULL, PRIMARY KEY(provider)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE storage_connection_probes');
        $this->addSql('ALTER TABLE platform_settings DROP upload_storage_provider');
    }
}
