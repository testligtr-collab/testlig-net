<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'M25 e-posta bildirimi: user_email_digests';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE user_email_digests (subscribed_at DATETIME NOT NULL, last_sent_at DATETIME DEFAULT NULL, user_id BINARY(16) NOT NULL, PRIMARY KEY (user_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE user_email_digests ADD CONSTRAINT FK_6D22CA94A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE user_email_digests');
    }
}
