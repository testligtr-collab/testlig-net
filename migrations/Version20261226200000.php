<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M20-video-library: independent YouTube/Vimeo catalog and student watch marks.
 * File upload and streaming stay out of scope.
 */
final class Version20261226200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create video_library_items and student_video_watches';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE video_library_items (id BINARY(16) NOT NULL, title VARCHAR(180) NOT NULL, description VARCHAR(500) NOT NULL, provider VARCHAR(16) NOT NULL, provider_video_id VARCHAR(32) NOT NULL, status VARCHAR(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, published_at DATETIME DEFAULT NULL, catalog_topic_id BINARY(16) NOT NULL, created_by_id BINARY(16) NOT NULL, published_by_id BINARY(16) DEFAULT NULL, INDEX idx_vli_topic_status (catalog_topic_id, status), INDEX IDX_VLI_CREATED_BY (created_by_id), INDEX IDX_VLI_PUBLISHED_BY (published_by_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE video_library_items ADD CONSTRAINT FK_VLI_TOPIC FOREIGN KEY (catalog_topic_id) REFERENCES catalog_topics (id)');
        $this->addSql('ALTER TABLE video_library_items ADD CONSTRAINT FK_VLI_CREATED_BY FOREIGN KEY (created_by_id) REFERENCES users (id)');
        $this->addSql('ALTER TABLE video_library_items ADD CONSTRAINT FK_VLI_PUBLISHED_BY FOREIGN KEY (published_by_id) REFERENCES users (id)');
        $this->addSql('CREATE TABLE student_video_watches (user_id BINARY(16) NOT NULL, watch_key VARCHAR(40) NOT NULL, watched_at DATETIME NOT NULL, INDEX IDX_75F9C709A76ED395 (user_id), PRIMARY KEY (user_id, watch_key)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE student_video_watches ADD CONSTRAINT FK_SVW_USER FOREIGN KEY (user_id) REFERENCES users (id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE student_video_watches DROP FOREIGN KEY FK_SVW_USER');
        $this->addSql('DROP TABLE student_video_watches');
        $this->addSql('ALTER TABLE video_library_items DROP FOREIGN KEY FK_VLI_TOPIC');
        $this->addSql('ALTER TABLE video_library_items DROP FOREIGN KEY FK_VLI_CREATED_BY');
        $this->addSql('ALTER TABLE video_library_items DROP FOREIGN KEY FK_VLI_PUBLISHED_BY');
        $this->addSql('DROP TABLE video_library_items');
    }
}
