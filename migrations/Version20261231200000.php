<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Rol bölümleri: kısıtlı yönetici rolleri için bölüm aç/kapat (role_section_settings)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE role_section_settings (role_name VARCHAR(32) NOT NULL, section VARCHAR(40) NOT NULL, enabled TINYINT NOT NULL, updated_at DATETIME NOT NULL, updated_by_id BINARY(16) DEFAULT NULL, INDEX IDX_43E46373896DBBDE (updated_by_id), PRIMARY KEY (role_name, section)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE role_section_settings ADD CONSTRAINT FK_43E46373896DBBDE FOREIGN KEY (updated_by_id) REFERENCES users (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE role_section_settings DROP FOREIGN KEY FK_43E46373896DBBDE');
        $this->addSql('DROP TABLE role_section_settings');
    }
}
