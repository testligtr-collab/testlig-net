<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'M26 destek yazışması: support_ticket_messages';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE support_ticket_messages (id BINARY(16) NOT NULL, from_staff TINYINT NOT NULL, body TEXT NOT NULL, created_at DATETIME NOT NULL, ticket_id BINARY(16) NOT NULL, author_id BINARY(16) DEFAULT NULL, INDEX IDX_79A0F7CE700047D2 (ticket_id), INDEX IDX_79A0F7CEF675F31B (author_id), INDEX idx_support_ticket_messages_ticket (ticket_id, created_at), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE support_ticket_messages ADD CONSTRAINT FK_79A0F7CE700047D2 FOREIGN KEY (ticket_id) REFERENCES support_tickets (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE support_ticket_messages ADD CONSTRAINT FK_79A0F7CEF675F31B FOREIGN KEY (author_id) REFERENCES users (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE support_ticket_messages');
    }
}
