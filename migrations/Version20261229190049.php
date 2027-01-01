<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229190049 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'KVKK: kullanım koşulları, gizlilik metni ve veli onayı kayıtları (legal_consents)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE legal_consents (id BINARY(16) NOT NULL, document_key VARCHAR(40) NOT NULL, document_version VARCHAR(80) NOT NULL, content_digest VARCHAR(64) DEFAULT NULL, channel VARCHAR(24) NOT NULL, accepted_at DATETIME NOT NULL, user_id BINARY(16) NOT NULL, given_by_id BINARY(16) DEFAULT NULL, INDEX IDX_AC17BAA6A76ED395 (user_id), INDEX IDX_AC17BAA66EBC53EE (given_by_id), INDEX idx_legal_consent_user_doc (user_id, document_key, document_version), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE legal_consents ADD CONSTRAINT FK_AC17BAA6A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE legal_consents ADD CONSTRAINT FK_AC17BAA66EBC53EE FOREIGN KEY (given_by_id) REFERENCES users (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE legal_consents DROP FOREIGN KEY FK_AC17BAA6A76ED395');
        $this->addSql('ALTER TABLE legal_consents DROP FOREIGN KEY FK_AC17BAA66EBC53EE');
        $this->addSql('DROP TABLE legal_consents');
    }
}
