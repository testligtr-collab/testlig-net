<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M23 Q&A moderation visibility state, version guard, and admin-only reason metadata.
 * Existing V1 questions default to 'visible'.
 */
final class Version20261130120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add visibility, moderation_reason, moderated_by_id, moderated_at, and moderation_version to qna_questions.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE qna_questions ADD visibility VARCHAR(32) DEFAULT 'visible' NOT NULL, ADD moderation_reason VARCHAR(500) DEFAULT NULL, ADD moderated_by_id BINARY(16) DEFAULT NULL, ADD moderated_at DATETIME DEFAULT NULL, ADD moderation_version INT UNSIGNED DEFAULT 0 NOT NULL");
        $this->addSql('ALTER TABLE qna_questions ADD CONSTRAINT FK_QNA_Q_MODERATED_BY FOREIGN KEY (moderated_by_id) REFERENCES users (id) ON DELETE RESTRICT');
        $this->addSql('CREATE INDEX idx_qna_q_vis_created ON qna_questions (visibility, created_at, id)');
        $this->addSql('CREATE INDEX idx_qna_q_vis_subj_created ON qna_questions (visibility, canonical_subject_id, created_at, id)');
        $this->addSql('CREATE INDEX idx_qna_q_moderated_by ON qna_questions (moderated_by_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE qna_questions DROP FOREIGN KEY FK_QNA_Q_MODERATED_BY');
        $this->addSql('DROP INDEX idx_qna_q_vis_created ON qna_questions');
        $this->addSql('DROP INDEX idx_qna_q_vis_subj_created ON qna_questions');
        $this->addSql('DROP INDEX idx_qna_q_moderated_by ON qna_questions');
        $this->addSql('ALTER TABLE qna_questions DROP visibility, DROP moderation_reason, DROP moderated_by_id, DROP moderated_at, DROP moderation_version');
    }
}
