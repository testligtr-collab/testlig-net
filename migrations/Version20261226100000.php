<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M01 deneme üyeliği: one reminder e-mail per trial license.
 */
final class Version20261226100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create trial_reminders';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE trial_reminders (sent_at DATETIME NOT NULL, license_id BINARY(16) NOT NULL, PRIMARY KEY (license_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE trial_reminders ADD CONSTRAINT FK_F3294F51460F904B FOREIGN KEY (license_id) REFERENCES access_licenses (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE trial_reminders');
    }
}
