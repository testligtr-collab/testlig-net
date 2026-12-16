<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M25-notifications: central in-app notification inbox. Inserts no rows.
 */
final class Version20261207190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create user_notifications with ownership, read state, targets, and idempotency.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE user_notifications (
            id BINARY(16) NOT NULL,
            recipient_id BINARY(16) NOT NULL,
            type VARCHAR(32) NOT NULL,
            title VARCHAR(150) NOT NULL,
            body VARCHAR(300) NOT NULL,
            source_type VARCHAR(64) NOT NULL,
            source_id BINARY(16) NOT NULL,
            target_route VARCHAR(120) DEFAULT NULL,
            target_params JSON DEFAULT NULL,
            idempotency_key VARCHAR(191) NOT NULL,
            created_at DATETIME NOT NULL,
            read_at DATETIME DEFAULT NULL,
            UNIQUE INDEX uniq_user_notification_idempotency (idempotency_key),
            INDEX idx_user_notification_recipient_created (recipient_id, created_at, id),
            INDEX idx_user_notification_recipient_read_created (recipient_id, read_at, created_at, id),
            INDEX idx_user_notification_type_created (type, created_at, id),
            PRIMARY KEY (id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE user_notifications ADD CONSTRAINT FK_USER_NOTIFICATION_RECIPIENT FOREIGN KEY (recipient_id) REFERENCES users (id) ON DELETE RESTRICT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE user_notifications DROP FOREIGN KEY FK_USER_NOTIFICATION_RECIPIENT');
        $this->addSql('DROP TABLE user_notifications');
    }
}
