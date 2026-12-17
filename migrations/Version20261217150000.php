<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Encrypted SuperAdmin storage credentials. Ciphertext only; plaintext secrets are never stored.
 */
final class Version20261217150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add storage_credential for encrypted Bunny and R2 connection fields.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE storage_credential (provider VARCHAR(16) NOT NULL, field_name VARCHAR(32) NOT NULL, encrypted_value LONGTEXT NOT NULL, last4 VARCHAR(4) DEFAULT NULL, version INT NOT NULL, updated_by_id BINARY(16) DEFAULT NULL, updated_at DATETIME NOT NULL, INDEX idx_storage_credential_updated_by (updated_by_id), PRIMARY KEY(provider, field_name)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE storage_credential');
    }
}
