<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Görev 78 PR B: relation table for the subjects a teacher teaches. Additive only.
 * Existing profiles copy their single subject_id into the new table; subject_id stays unchanged.
 */
final class Version20261222150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add teacher_professional_profile_subjects for teachers with more than one subject.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE teacher_professional_profile_subjects (teacher_professional_profile_id BINARY(16) NOT NULL, subject_id BINARY(16) NOT NULL, INDEX idx_teacher_profile_subjects_subject (subject_id), PRIMARY KEY (teacher_professional_profile_id, subject_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE teacher_professional_profile_subjects ADD CONSTRAINT FK_TEACHER_PROFILE_SUBJECTS_PROFILE FOREIGN KEY (teacher_professional_profile_id) REFERENCES teacher_professional_profiles (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE teacher_professional_profile_subjects ADD CONSTRAINT FK_TEACHER_PROFILE_SUBJECTS_SUBJECT FOREIGN KEY (subject_id) REFERENCES subjects (id) ON DELETE RESTRICT');
        $this->addSql('INSERT INTO teacher_professional_profile_subjects (teacher_professional_profile_id, subject_id) SELECT id, subject_id FROM teacher_professional_profiles');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE teacher_professional_profile_subjects DROP FOREIGN KEY FK_TEACHER_PROFILE_SUBJECTS_PROFILE');
        $this->addSql('ALTER TABLE teacher_professional_profile_subjects DROP FOREIGN KEY FK_TEACHER_PROFILE_SUBJECTS_SUBJECT');
        $this->addSql('DROP TABLE teacher_professional_profile_subjects');
    }
}
