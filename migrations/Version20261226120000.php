<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M02 kodla sınav: teacher codes for one class assignment; guest runs remember the code and name.
 */
final class Version20261226120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create exam_access_codes; guest_exam_runs.access_code_id and display_name';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE exam_access_codes (id BINARY(16) NOT NULL, code VARCHAR(16) NOT NULL, created_at DATETIME NOT NULL, revoked_at DATETIME DEFAULT NULL, delivery_id BINARY(16) NOT NULL, created_by_id BINARY(16) DEFAULT NULL, UNIQUE INDEX UNIQ_7B249E2577153098 (code), INDEX IDX_7B249E2512136921 (delivery_id), INDEX IDX_7B249E25B03A8386 (created_by_id), INDEX idx_exam_access_codes_delivery (delivery_id, revoked_at), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE exam_access_codes ADD CONSTRAINT FK_7B249E2512136921 FOREIGN KEY (delivery_id) REFERENCES assessment_deliveries (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE exam_access_codes ADD CONSTRAINT FK_7B249E25B03A8386 FOREIGN KEY (created_by_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE guest_exam_runs ADD display_name VARCHAR(80) DEFAULT NULL, ADD access_code_id BINARY(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE guest_exam_runs ADD CONSTRAINT FK_CD1BBBC9EFFF2402 FOREIGN KEY (access_code_id) REFERENCES exam_access_codes (id) ON DELETE CASCADE');
        $this->addSql('CREATE INDEX IDX_CD1BBBC9EFFF2402 ON guest_exam_runs (access_code_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE guest_exam_runs DROP FOREIGN KEY FK_CD1BBBC9EFFF2402');
        $this->addSql('DROP INDEX IDX_CD1BBBC9EFFF2402 ON guest_exam_runs');
        $this->addSql('ALTER TABLE guest_exam_runs DROP display_name, DROP access_code_id');
        $this->addSql('DROP TABLE exam_access_codes');
    }
}
