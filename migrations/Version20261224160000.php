<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M06: classroom attendance.
 */
final class Version20261224160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add attendance_records';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE attendance_records (id BINARY(16) NOT NULL, attended_on DATE NOT NULL, status VARCHAR(16) NOT NULL, recorded_at DATETIME NOT NULL, institution_id BINARY(16) NOT NULL, classroom_id BINARY(16) NOT NULL, student_id BINARY(16) NOT NULL, recorded_by_id BINARY(16) DEFAULT NULL, INDEX IDX_9B5AB6446278D5A8 (classroom_id), INDEX IDX_9B5AB644CB944F1A (student_id), INDEX idx_attendance_student_day (student_id, attended_on), INDEX idx_attendance_recorded_by (recorded_by_id), INDEX idx_attendance_institution (institution_id), UNIQUE INDEX uniq_attendance_day (classroom_id, student_id, attended_on), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE attendance_records ADD CONSTRAINT FK_9B5AB64410405986 FOREIGN KEY (institution_id) REFERENCES institutions (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE attendance_records ADD CONSTRAINT FK_9B5AB6446278D5A8 FOREIGN KEY (classroom_id) REFERENCES classrooms (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE attendance_records ADD CONSTRAINT FK_9B5AB644CB944F1A FOREIGN KEY (student_id) REFERENCES users (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE attendance_records ADD CONSTRAINT FK_9B5AB644D05A957B FOREIGN KEY (recorded_by_id) REFERENCES users (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE attendance_records');
    }
}
