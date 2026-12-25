<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * X03 haftalık görevler: finished weekly quests.
 */
final class Version20261225130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create student_quest_completions';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE student_quest_completions (week VARCHAR(8) NOT NULL, quest_key VARCHAR(32) NOT NULL, completed_at DATETIME NOT NULL, user_id BINARY(16) NOT NULL, INDEX IDX_BB660462A76ED395 (user_id), PRIMARY KEY (user_id, week, quest_key)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE student_quest_completions ADD CONSTRAINT FK_BB660462A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE student_quest_completions');
    }
}
