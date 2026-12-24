<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Görev 83: a closed personal teacher workspace remembers when it may be purged.
 */
final class Version20261224110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add institutions.closure_purge_after';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE institutions ADD closure_purge_after DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE institutions DROP closure_purge_after');
    }
}
