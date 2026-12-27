<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M26-support: anonymous /iletisim tickets share support_tickets; spam is a queue flag.
 */
final class Version20261226220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Allow guest support tickets and spam marking on support_tickets';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE support_tickets DROP FOREIGN KEY FK_SUPPORT_TICKET_OWNER');
        $this->addSql('ALTER TABLE support_tickets CHANGE owner_id owner_id BINARY(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE support_tickets ADD guest_name VARCHAR(120) DEFAULT NULL, ADD guest_email VARCHAR(180) DEFAULT NULL, ADD guest_request_token VARCHAR(36) DEFAULT NULL, ADD spam TINYINT(1) DEFAULT 0 NOT NULL, ADD spam_marked_at DATETIME DEFAULT NULL, ADD spam_marked_by_id BINARY(16) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_support_ticket_guest_token ON support_tickets (guest_request_token)');
        $this->addSql('CREATE INDEX idx_support_ticket_spam_created ON support_tickets (spam, created_at, id)');
        $this->addSql('CREATE INDEX idx_support_ticket_spam_marked_by ON support_tickets (spam_marked_by_id)');
        $this->addSql('ALTER TABLE support_tickets ADD CONSTRAINT FK_SUPPORT_TICKET_OWNER FOREIGN KEY (owner_id) REFERENCES users (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE support_tickets ADD CONSTRAINT FK_SUPPORT_TICKET_SPAM_MARKED_BY FOREIGN KEY (spam_marked_by_id) REFERENCES users (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE support_tickets DROP FOREIGN KEY FK_SUPPORT_TICKET_SPAM_MARKED_BY');
        $this->addSql('ALTER TABLE support_tickets DROP FOREIGN KEY FK_SUPPORT_TICKET_OWNER');
        $this->addSql('DROP INDEX uniq_support_ticket_guest_token ON support_tickets');
        $this->addSql('DROP INDEX idx_support_ticket_spam_created ON support_tickets');
        $this->addSql('DROP INDEX idx_support_ticket_spam_marked_by ON support_tickets');
        $this->addSql('ALTER TABLE support_tickets DROP guest_name, DROP guest_email, DROP guest_request_token, DROP spam, DROP spam_marked_at, DROP spam_marked_by_id');
        $this->addSql('ALTER TABLE support_tickets CHANGE owner_id owner_id BINARY(16) NOT NULL');
        $this->addSql('ALTER TABLE support_tickets ADD CONSTRAINT FK_SUPPORT_TICKET_OWNER FOREIGN KEY (owner_id) REFERENCES users (id) ON DELETE RESTRICT');
    }
}
