<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Görev 85 PR C: anonymous daily unanswered Tigi counter. No question text.
 */
final class Version20261224060000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add tigi_unanswered_days counter table';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE tigi_unanswered_days (day DATE NOT NULL, unanswered_count INT NOT NULL, PRIMARY KEY(day)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE tigi_unanswered_days');
    }
}
