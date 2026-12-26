<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M05 şube yöneticisi: which institution member may see which branch in the read-only panel.
 */
final class Version20261226171000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create institution_branch_managers';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE institution_branch_managers (id BINARY(16) NOT NULL, assigned_at DATETIME NOT NULL, branch_id BINARY(16) NOT NULL, membership_id BINARY(16) NOT NULL, assigned_by_id BINARY(16) DEFAULT NULL, INDEX IDX_67CB2C4EDCD6CC49 (branch_id), INDEX IDX_67CB2C4E1FB354CD (membership_id), INDEX IDX_67CB2C4E6E6F1246 (assigned_by_id), UNIQUE INDEX uniq_branch_manager (branch_id, membership_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE institution_branch_managers ADD CONSTRAINT FK_67CB2C4EDCD6CC49 FOREIGN KEY (branch_id) REFERENCES institution_branches (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE institution_branch_managers ADD CONSTRAINT FK_67CB2C4E1FB354CD FOREIGN KEY (membership_id) REFERENCES institution_memberships (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE institution_branch_managers ADD CONSTRAINT FK_67CB2C4E6E6F1246 FOREIGN KEY (assigned_by_id) REFERENCES users (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE institution_branch_managers');
    }
}
