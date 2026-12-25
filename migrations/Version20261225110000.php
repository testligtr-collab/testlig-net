<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M25 bildirim tercihleri: notification types a user turned off.
 */
final class Version20261225110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create user_notification_mutes';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE user_notification_mutes (type VARCHAR(40) NOT NULL, muted_at DATETIME NOT NULL, user_id BINARY(16) NOT NULL, INDEX IDX_13EF68A5A76ED395 (user_id), PRIMARY KEY (user_id, type)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE user_notification_mutes ADD CONSTRAINT FK_13EF68A5A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE user_notification_mutes');
    }
}
