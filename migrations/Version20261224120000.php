<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M33 KVKK: account erasure requests.
 */
final class Version20261224120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add privacy_requests';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE privacy_requests (id BINARY(16) NOT NULL, status VARCHAR(16) NOT NULL, note VARCHAR(500) DEFAULT NULL, resolution VARCHAR(500) DEFAULT NULL, created_at DATETIME NOT NULL, closed_at DATETIME DEFAULT NULL, user_id BINARY(16) NOT NULL, closed_by_id BINARY(16) DEFAULT NULL, INDEX idx_privacy_request_status_created (status, created_at), INDEX idx_privacy_request_user (user_id), INDEX idx_privacy_request_closed_by (closed_by_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE privacy_requests ADD CONSTRAINT FK_664CB9D2A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE privacy_requests ADD CONSTRAINT FK_664CB9D2E1FA7797 FOREIGN KEY (closed_by_id) REFERENCES users (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE privacy_requests');
    }
}
