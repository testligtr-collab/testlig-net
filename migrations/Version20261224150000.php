<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M25: institution announcements.
 */
final class Version20261224150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add announcements';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE announcements (id BINARY(16) NOT NULL, audience VARCHAR(16) NOT NULL, title VARCHAR(120) NOT NULL, body LONGTEXT NOT NULL, created_at DATETIME NOT NULL, expires_at DATETIME NOT NULL, archived_at DATETIME DEFAULT NULL, institution_id BINARY(16) NOT NULL, classroom_id BINARY(16) DEFAULT NULL, author_id BINARY(16) NOT NULL, INDEX IDX_F422A9D10405986 (institution_id), INDEX idx_announcement_institution_created (institution_id, created_at), INDEX idx_announcement_classroom (classroom_id), INDEX idx_announcement_author (author_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE announcements ADD CONSTRAINT FK_F422A9D10405986 FOREIGN KEY (institution_id) REFERENCES institutions (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE announcements ADD CONSTRAINT FK_F422A9D6278D5A8 FOREIGN KEY (classroom_id) REFERENCES classrooms (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE announcements ADD CONSTRAINT FK_F422A9DF675F31B FOREIGN KEY (author_id) REFERENCES users (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE announcements');
    }
}
