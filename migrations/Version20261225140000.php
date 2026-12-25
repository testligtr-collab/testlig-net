<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M02 üye kodu: optional member code to sign in with instead of the e-mail address.
 */
final class Version20261225140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add users.member_code';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE users ADD member_code VARCHAR(12) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_users_member_code ON users (member_code)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX uniq_users_member_code ON users');
        $this->addSql('ALTER TABLE users DROP member_code');
    }
}
