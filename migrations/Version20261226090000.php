<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Görev 91: questions a student saved from a finished result page.
 */
final class Version20261226090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create student_saved_questions';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE student_saved_questions (item_key VARCHAR(64) NOT NULL, note VARCHAR(300) DEFAULT NULL, saved_at DATETIME NOT NULL, user_id BINARY(16) NOT NULL, INDEX IDX_E3A3950EA76ED395 (user_id), INDEX idx_ssq_user_saved (user_id, saved_at), PRIMARY KEY (user_id, item_key)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE student_saved_questions ADD CONSTRAINT FK_E3A3950EA76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE student_saved_questions');
    }
}
