<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * X02 Yanlışlarım: questions the student re-solved correctly leave the notebook.
 */
final class Version20261224180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create student_mistake_mastery';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE student_mistake_mastery (item_key VARCHAR(64) NOT NULL, mastered_at DATETIME NOT NULL, user_id BINARY(16) NOT NULL, INDEX IDX_1C3B7251A76ED395 (user_id), PRIMARY KEY (user_id, item_key)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE student_mistake_mastery ADD CONSTRAINT FK_1C3B7251A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE student_mistake_mastery');
    }
}
