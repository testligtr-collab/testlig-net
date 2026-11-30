<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M23 public Q&A showcase publications (editorial anonymized copy linked to a single QnaQuestion).
 */
final class Version20261130150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create qna_public_publications table for editorial public Q&A showcase publishing.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE qna_public_publications (id BINARY(16) NOT NULL, question_id BINARY(16) NOT NULL, created_by_id BINARY(16) NOT NULL, updated_by_id BINARY(16) NOT NULL, published_by_id BINARY(16) DEFAULT NULL, unpublished_by_id BINARY(16) DEFAULT NULL, slug VARCHAR(180) NOT NULL, public_title VARCHAR(180) NOT NULL, public_question_text LONGTEXT NOT NULL, public_answer_text LONGTEXT NOT NULL, status VARCHAR(32) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, published_at DATETIME DEFAULT NULL, unpublished_at DATETIME DEFAULT NULL, version INT UNSIGNED DEFAULT 0 NOT NULL, UNIQUE INDEX uniq_qna_pub_question (question_id), UNIQUE INDEX uniq_qna_pub_slug (slug), INDEX idx_qna_pub_status_published (status, published_at, id), INDEX idx_qna_pub_status_updated (status, updated_at, id), INDEX idx_qna_pub_created_by (created_by_id), INDEX idx_qna_pub_updated_by (updated_by_id), INDEX idx_qna_pub_published_by (published_by_id), INDEX idx_qna_pub_unpublished_by (unpublished_by_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE qna_public_publications ADD CONSTRAINT FK_QNA_PUB_QUESTION FOREIGN KEY (question_id) REFERENCES qna_questions (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE qna_public_publications ADD CONSTRAINT FK_QNA_PUB_CREATED_BY FOREIGN KEY (created_by_id) REFERENCES users (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE qna_public_publications ADD CONSTRAINT FK_QNA_PUB_UPDATED_BY FOREIGN KEY (updated_by_id) REFERENCES users (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE qna_public_publications ADD CONSTRAINT FK_QNA_PUB_PUBLISHED_BY FOREIGN KEY (published_by_id) REFERENCES users (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE qna_public_publications ADD CONSTRAINT FK_QNA_PUB_UNPUBLISHED_BY FOREIGN KEY (unpublished_by_id) REFERENCES users (id) ON DELETE RESTRICT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE qna_public_publications DROP FOREIGN KEY FK_QNA_PUB_QUESTION');
        $this->addSql('ALTER TABLE qna_public_publications DROP FOREIGN KEY FK_QNA_PUB_CREATED_BY');
        $this->addSql('ALTER TABLE qna_public_publications DROP FOREIGN KEY FK_QNA_PUB_UPDATED_BY');
        $this->addSql('ALTER TABLE qna_public_publications DROP FOREIGN KEY FK_QNA_PUB_PUBLISHED_BY');
        $this->addSql('ALTER TABLE qna_public_publications DROP FOREIGN KEY FK_QNA_PUB_UNPUBLISHED_BY');
        $this->addSql('DROP TABLE qna_public_publications');
    }
}
