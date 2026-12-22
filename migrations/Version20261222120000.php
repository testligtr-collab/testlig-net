<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Görev 78 PR A: school list details, student school link, school suggestions and teacher
 * teaching kind. Additive only: existing rows keep their values and the new columns are null.
 */
final class Version20261222120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add school list fields, student_profiles.school_location_id, school_suggestions and teacher teaching kind.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE locations ADD school_type VARCHAR(16) DEFAULT NULL, ADD meb_code VARCHAR(32) DEFAULT NULL, ADD stages JSON DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_locations_meb_code ON locations (meb_code)');

        $this->addSql('ALTER TABLE student_profiles ADD school_location_id BINARY(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE student_profiles ADD CONSTRAINT FK_STUDENT_PROFILES_SCHOOL FOREIGN KEY (school_location_id) REFERENCES locations (id) ON DELETE RESTRICT');
        $this->addSql('CREATE INDEX idx_student_profiles_school ON student_profiles (school_location_id)');

        $this->addSql('ALTER TABLE teacher_professional_profiles ADD teaching_kind VARCHAR(16) DEFAULT NULL, ADD exam_targets JSON DEFAULT NULL');

        $this->addSql('CREATE TABLE school_suggestions (id BINARY(16) NOT NULL, suggested_by_user_id BINARY(16) DEFAULT NULL, province_location_id BINARY(16) NOT NULL, district_location_id BINARY(16) NOT NULL, name VARCHAR(150) NOT NULL, school_type VARCHAR(16) DEFAULT NULL, status VARCHAR(16) NOT NULL, linked_location_id BINARY(16) DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, decided_at DATETIME DEFAULT NULL, INDEX idx_school_suggestions_status (status, created_at), INDEX idx_school_suggestions_user (suggested_by_user_id), INDEX idx_school_suggestions_district (district_location_id), INDEX idx_school_suggestions_linked (linked_location_id), INDEX IDX_SCHOOL_SUGGESTIONS_PROVINCE (province_location_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE school_suggestions ADD CONSTRAINT FK_SCHOOL_SUGGESTIONS_USER FOREIGN KEY (suggested_by_user_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE school_suggestions ADD CONSTRAINT FK_SCHOOL_SUGGESTIONS_PROVINCE FOREIGN KEY (province_location_id) REFERENCES locations (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE school_suggestions ADD CONSTRAINT FK_SCHOOL_SUGGESTIONS_DISTRICT FOREIGN KEY (district_location_id) REFERENCES locations (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE school_suggestions ADD CONSTRAINT FK_SCHOOL_SUGGESTIONS_LINKED FOREIGN KEY (linked_location_id) REFERENCES locations (id) ON DELETE RESTRICT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE school_suggestions DROP FOREIGN KEY FK_SCHOOL_SUGGESTIONS_USER');
        $this->addSql('ALTER TABLE school_suggestions DROP FOREIGN KEY FK_SCHOOL_SUGGESTIONS_PROVINCE');
        $this->addSql('ALTER TABLE school_suggestions DROP FOREIGN KEY FK_SCHOOL_SUGGESTIONS_DISTRICT');
        $this->addSql('ALTER TABLE school_suggestions DROP FOREIGN KEY FK_SCHOOL_SUGGESTIONS_LINKED');
        $this->addSql('DROP TABLE school_suggestions');

        $this->addSql('ALTER TABLE teacher_professional_profiles DROP teaching_kind, DROP exam_targets');

        $this->addSql('ALTER TABLE student_profiles DROP FOREIGN KEY FK_STUDENT_PROFILES_SCHOOL');
        $this->addSql('DROP INDEX idx_student_profiles_school ON student_profiles');
        $this->addSql('ALTER TABLE student_profiles DROP school_location_id');

        $this->addSql('DROP INDEX uniq_locations_meb_code ON locations');
        $this->addSql('ALTER TABLE locations DROP school_type, DROP meb_code, DROP stages');
    }
}
