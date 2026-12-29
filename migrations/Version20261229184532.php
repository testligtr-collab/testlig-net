<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229184532 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'KVKK: kullanım koşulları ve gizlilik metni onay kayıtları (legal_consents)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE legal_consents (id BINARY(16) NOT NULL, document_key VARCHAR(40) NOT NULL, document_version VARCHAR(80) NOT NULL, content_digest VARCHAR(64) DEFAULT NULL, channel VARCHAR(24) NOT NULL, accepted_at DATETIME NOT NULL, user_id BINARY(16) NOT NULL, INDEX IDX_AC17BAA6A76ED395 (user_id), UNIQUE INDEX uniq_legal_consent_user_doc_version (user_id, document_key, document_version), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE legal_consents ADD CONSTRAINT FK_AC17BAA6A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE legal_consents DROP FOREIGN KEY FK_AC17BAA6A76ED395');
        $this->addSql('DROP TABLE legal_consents');
    }
}
