<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Görev 82 PR A: username login for institution-managed student accounts.
 */
final class Version20261224060000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add username and account_origin to users';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE users ADD username VARCHAR(64) DEFAULT NULL, ADD account_origin VARCHAR(32) DEFAULT \'self_service\' NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_users_username ON users (username)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX uniq_users_username ON users');
        $this->addSql('ALTER TABLE users DROP username, DROP account_origin');
    }
}
