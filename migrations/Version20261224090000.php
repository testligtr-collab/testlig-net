<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Görev 83 PR T2: classroom join codes for personal teacher workspaces.
 */
final class Version20261224090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create classroom_join_codes';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE classroom_join_codes (id BINARY(16) NOT NULL, code VARCHAR(12) NOT NULL, created_at DATETIME NOT NULL, rotated_at DATETIME NOT NULL, classroom_id BINARY(16) NOT NULL, UNIQUE INDEX uniq_cjc_classroom (classroom_id), UNIQUE INDEX uniq_cjc_code (code), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE classroom_join_codes ADD CONSTRAINT FK_42EA81B76278D5A8 FOREIGN KEY (classroom_id) REFERENCES classrooms (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE classroom_join_codes');
    }
}
