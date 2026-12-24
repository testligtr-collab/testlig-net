<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M07: teacher notes to students.
 */
final class Version20261224130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add student_notes';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE student_notes (id BINARY(16) NOT NULL, body LONGTEXT NOT NULL, created_at DATETIME NOT NULL, read_at DATETIME DEFAULT NULL, institution_id BINARY(16) NOT NULL, classroom_id BINARY(16) NOT NULL, student_id BINARY(16) NOT NULL, author_id BINARY(16) NOT NULL, INDEX IDX_892CDF116278D5A8 (classroom_id), INDEX IDX_892CDF11CB944F1A (student_id), INDEX idx_student_note_student_created (student_id, created_at), INDEX idx_student_note_classroom_created (classroom_id, created_at), INDEX idx_student_note_author (author_id), INDEX idx_student_note_institution (institution_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE student_notes ADD CONSTRAINT FK_892CDF1110405986 FOREIGN KEY (institution_id) REFERENCES institutions (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE student_notes ADD CONSTRAINT FK_892CDF116278D5A8 FOREIGN KEY (classroom_id) REFERENCES classrooms (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE student_notes ADD CONSTRAINT FK_892CDF11CB944F1A FOREIGN KEY (student_id) REFERENCES users (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE student_notes ADD CONSTRAINT FK_892CDF11F675F31B FOREIGN KEY (author_id) REFERENCES users (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE student_notes');
    }
}
