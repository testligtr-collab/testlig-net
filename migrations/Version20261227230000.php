<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'M02 Hotmail/Outlook ile giriş: microsoft_login_settings, user_microsoft_identities';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE user_microsoft_identities (microsoft_sub VARCHAR(64) NOT NULL, linked_at DATETIME NOT NULL, last_login_at DATETIME NOT NULL, user_id BINARY(16) NOT NULL, UNIQUE INDEX uniq_user_microsoft_sub (microsoft_sub), PRIMARY KEY (user_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE microsoft_login_settings (settings_key VARCHAR(16) NOT NULL, enabled TINYINT NOT NULL, client_id VARCHAR(255) NOT NULL, client_secret_cipher LONGTEXT DEFAULT NULL, secret_last4 VARCHAR(8) DEFAULT NULL, updated_at DATETIME DEFAULT NULL, updated_by_id BINARY(16) DEFAULT NULL, INDEX IDX_ECDAD8BE896DBBDE (updated_by_id), PRIMARY KEY (settings_key)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE user_microsoft_identities ADD CONSTRAINT FK_21C741E6A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE microsoft_login_settings ADD CONSTRAINT FK_ECDAD8BE896DBBDE FOREIGN KEY (updated_by_id) REFERENCES users (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE user_microsoft_identities');
        $this->addSql('DROP TABLE microsoft_login_settings');
    }
}
