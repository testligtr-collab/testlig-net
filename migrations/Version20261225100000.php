<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * X03 oyunlaştırma: badges a student earned.
 */
final class Version20261225100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create student_badges';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE student_badges (badge_key VARCHAR(40) NOT NULL, awarded_at DATETIME NOT NULL, user_id BINARY(16) NOT NULL, INDEX IDX_F6C08B1AA76ED395 (user_id), PRIMARY KEY (user_id, badge_key)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE student_badges ADD CONSTRAINT FK_F6C08B1AA76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE student_badges');
    }
}
