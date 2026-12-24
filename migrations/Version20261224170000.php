<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Görev 89: institution calendar events. Cancellation keeps the row.
 */
final class Version20261224170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add institution_events';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE institution_events (id BINARY(16) NOT NULL, title VARCHAR(120) NOT NULL, description VARCHAR(1000) DEFAULT NULL, starts_on DATE NOT NULL, ends_on DATE DEFAULT NULL, kind VARCHAR(16) NOT NULL, created_at DATETIME NOT NULL, cancelled_at DATETIME DEFAULT NULL, institution_id BINARY(16) NOT NULL, classroom_id BINARY(16) DEFAULT NULL, author_id BINARY(16) NOT NULL, INDEX idx_institution_event_institution_start (institution_id, starts_on), INDEX idx_institution_event_classroom (classroom_id), INDEX idx_institution_event_author (author_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE institution_events ADD CONSTRAINT FK_INSTITUTION_EVENT_INSTITUTION FOREIGN KEY (institution_id) REFERENCES institutions (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE institution_events ADD CONSTRAINT FK_INSTITUTION_EVENT_CLASSROOM FOREIGN KEY (classroom_id) REFERENCES classrooms (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE institution_events ADD CONSTRAINT FK_INSTITUTION_EVENT_AUTHOR FOREIGN KEY (author_id) REFERENCES users (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE institution_events DROP FOREIGN KEY FK_INSTITUTION_EVENT_INSTITUTION');
        $this->addSql('ALTER TABLE institution_events DROP FOREIGN KEY FK_INSTITUTION_EVENT_CLASSROOM');
        $this->addSql('ALTER TABLE institution_events DROP FOREIGN KEY FK_INSTITUTION_EVENT_AUTHOR');
        $this->addSql('DROP TABLE institution_events');
    }
}
