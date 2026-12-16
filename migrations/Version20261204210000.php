<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M26-support: user support tickets with a single inline SuperAdmin reply.
 *
 * Inserts no rows. UNIQUE(owner_id, request_token) makes a retried create form
 * return the existing ticket instead of opening a second one.
 */
final class Version20261204210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create support_tickets table for M26-support ticket V1.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE support_tickets (
            id BINARY(16) NOT NULL,
            owner_id BINARY(16) NOT NULL,
            request_token VARCHAR(36) NOT NULL,
            subject VARCHAR(120) NOT NULL,
            body TEXT NOT NULL,
            status VARCHAR(32) NOT NULL,
            created_at DATETIME NOT NULL,
            reply_body TEXT DEFAULT NULL,
            replied_by_id BINARY(16) DEFAULT NULL,
            replied_at DATETIME DEFAULT NULL,
            version INT UNSIGNED DEFAULT 0 NOT NULL,
            UNIQUE INDEX uniq_support_ticket_owner_token (owner_id, request_token),
            INDEX idx_support_ticket_owner_created (owner_id, created_at, id),
            INDEX idx_support_ticket_status_created (status, created_at, id),
            INDEX idx_support_ticket_created (created_at, id),
            INDEX idx_support_ticket_replied_by (replied_by_id),
            PRIMARY KEY (id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE support_tickets ADD CONSTRAINT FK_SUPPORT_TICKET_OWNER FOREIGN KEY (owner_id) REFERENCES users (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE support_tickets ADD CONSTRAINT FK_SUPPORT_TICKET_REPLIED_BY FOREIGN KEY (replied_by_id) REFERENCES users (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE support_tickets DROP FOREIGN KEY FK_SUPPORT_TICKET_OWNER');
        $this->addSql('ALTER TABLE support_tickets DROP FOREIGN KEY FK_SUPPORT_TICKET_REPLIED_BY');
        $this->addSql('DROP TABLE support_tickets');
    }
}
