<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M25: per-type e-mail mutes for the daily digest, plus a prune index on read notifications.
 */
final class Version20261226120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create user_notification_email_mutes and index user_notifications.read_at';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE user_notification_email_mutes (type VARCHAR(40) NOT NULL, muted_at DATETIME NOT NULL, user_id BINARY(16) NOT NULL, INDEX IDX_2D1CA9A2A76ED395 (user_id), PRIMARY KEY (user_id, type)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE user_notification_email_mutes ADD CONSTRAINT FK_2D1CA9A2A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
        $this->addSql('CREATE INDEX idx_user_notification_read_at ON user_notifications (read_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_user_notification_read_at ON user_notifications');
        $this->addSql('DROP TABLE user_notification_email_mutes');
    }
}
