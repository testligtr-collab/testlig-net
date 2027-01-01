<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230223000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Depolama: soru görselleri ve veritabanı yedekleri için ayrı yer seçimi';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE platform_settings ADD image_storage_provider VARCHAR(16) DEFAULT NULL, ADD backup_storage_provider VARCHAR(16) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE platform_settings DROP image_storage_provider, DROP backup_storage_provider');
    }
}
