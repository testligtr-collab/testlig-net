<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'M05 şube–sınıf bağı: institution_branch_classrooms';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE institution_branch_classrooms (assigned_at DATETIME NOT NULL, classroom_id BINARY(16) NOT NULL, branch_id BINARY(16) NOT NULL, INDEX IDX_3F8BD8D6DCD6CC49 (branch_id), PRIMARY KEY (classroom_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE institution_branch_classrooms ADD CONSTRAINT FK_3F8BD8D66278D5A8 FOREIGN KEY (classroom_id) REFERENCES classrooms (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE institution_branch_classrooms ADD CONSTRAINT FK_3F8BD8D6DCD6CC49 FOREIGN KEY (branch_id) REFERENCES institution_branches (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE institution_branch_classrooms');
    }
}
