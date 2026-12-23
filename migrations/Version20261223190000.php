<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Görev 81 PR B: student interactive play results. Additive only.
 */
final class Version20261223190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add interactive_attempts for signed-in student game and simulation results.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE interactive_attempts (id BINARY(16) NOT NULL, user_id BINARY(16) NOT NULL, content_id BINARY(16) NOT NULL, revision_id BINARY(16) NOT NULL, content_hash VARCHAR(64) NOT NULL, score INT NOT NULL, correct INT NOT NULL, wrong INT NOT NULL, best_streak INT DEFAULT NULL, duration_seconds INT NOT NULL, started_at DATETIME NOT NULL, finished_at DATETIME NOT NULL, INDEX idx_ia_user_finished (user_id, finished_at), INDEX idx_ia_user_content (user_id, content_id), INDEX IDX_A849F12484A0A3ED (content_id), INDEX IDX_A849F1241DFA7C8F (revision_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE interactive_attempts ADD CONSTRAINT FK_IA_USER FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE interactive_attempts ADD CONSTRAINT FK_IA_CONTENT FOREIGN KEY (content_id) REFERENCES learning_contents (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE interactive_attempts ADD CONSTRAINT FK_IA_REVISION FOREIGN KEY (revision_id) REFERENCES learning_content_revisions (id) ON DELETE RESTRICT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE interactive_attempts DROP FOREIGN KEY FK_IA_USER');
        $this->addSql('ALTER TABLE interactive_attempts DROP FOREIGN KEY FK_IA_CONTENT');
        $this->addSql('ALTER TABLE interactive_attempts DROP FOREIGN KEY FK_IA_REVISION');
        $this->addSql('DROP TABLE interactive_attempts');
    }
}
