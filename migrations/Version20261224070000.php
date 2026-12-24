<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Görev 82 PR B: student number per institution membership.
 */
final class Version20261224070000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add school_number to institution_memberships';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE institution_memberships ADD school_number VARCHAR(20) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_membership_school_number ON institution_memberships (institution_id, school_number)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX uniq_membership_school_number ON institution_memberships');
        $this->addSql('ALTER TABLE institution_memberships DROP school_number');
    }
}
