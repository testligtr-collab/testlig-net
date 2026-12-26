<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M09 veli haftalık e-postası: opt-in rows.
 */
final class Version20261226110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create parent_weekly_emails';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE parent_weekly_emails (subscribed_at DATETIME NOT NULL, last_week DATE DEFAULT NULL, user_id BINARY(16) NOT NULL, PRIMARY KEY (user_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE parent_weekly_emails ADD CONSTRAINT FK_8D96A98DA76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE parent_weekly_emails');
    }
}
