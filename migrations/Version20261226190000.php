<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M19-documents: independent teacher PDF library with admin review.
 */
final class Version20261226190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create document_library_items';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE document_library_items (id BINARY(16) NOT NULL, title VARCHAR(180) NOT NULL, grade_level INT NOT NULL, status VARCHAR(16) NOT NULL, created_at DATETIME NOT NULL, published_at DATETIME DEFAULT NULL, created_by_id BINARY(16) NOT NULL, institution_id BINARY(16) DEFAULT NULL, subject_id BINARY(16) NOT NULL, catalog_topic_id BINARY(16) NOT NULL, document_asset_id BINARY(16) NOT NULL, published_by_id BINARY(16) DEFAULT NULL, INDEX idx_dli_status_created (status, created_at), INDEX idx_dli_created_by (created_by_id), INDEX idx_dli_institution (institution_id), INDEX idx_dli_subject_grade (subject_id, grade_level), INDEX idx_dli_topic (catalog_topic_id), UNIQUE INDEX uniq_dli_document_asset (document_asset_id), INDEX IDX_DLI_PUBLISHED_BY (published_by_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE document_library_items ADD CONSTRAINT FK_DLI_CREATED_BY FOREIGN KEY (created_by_id) REFERENCES users (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE document_library_items ADD CONSTRAINT FK_DLI_INSTITUTION FOREIGN KEY (institution_id) REFERENCES institutions (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE document_library_items ADD CONSTRAINT FK_DLI_SUBJECT FOREIGN KEY (subject_id) REFERENCES subjects (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE document_library_items ADD CONSTRAINT FK_DLI_TOPIC FOREIGN KEY (catalog_topic_id) REFERENCES catalog_topics (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE document_library_items ADD CONSTRAINT FK_DLI_ASSET FOREIGN KEY (document_asset_id) REFERENCES learning_document_assets (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE document_library_items ADD CONSTRAINT FK_DLI_PUBLISHED_BY FOREIGN KEY (published_by_id) REFERENCES users (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE document_library_items');
    }
}
