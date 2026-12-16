<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M27-news Blog: separate editorial blog_categories and blog_posts tables so
 * Blog lifecycle (draft/published/unpublished), slugs, categories, and queries
 * stay completely isolated from NewsArticle / NewsCategory.
 */
final class Version20261130180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create blog_categories and blog_posts tables for M27-news blog editorial and visitor workflows.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE blog_categories (
            id BINARY(16) NOT NULL,
            created_by_id BINARY(16) DEFAULT NULL,
            name VARCHAR(80) NOT NULL,
            slug VARCHAR(80) NOT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE INDEX uniq_blog_category_slug (slug),
            INDEX idx_blog_category_created_by (created_by_id),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');

        $this->addSql('CREATE TABLE blog_posts (
            id BINARY(16) NOT NULL,
            category_id BINARY(16) DEFAULT NULL,
            author_id BINARY(16) NOT NULL,
            last_content_editor_id BINARY(16) NOT NULL,
            published_by_id BINARY(16) DEFAULT NULL,
            unpublished_by_id BINARY(16) DEFAULT NULL,
            title VARCHAR(180) NOT NULL,
            slug VARCHAR(180) NOT NULL,
            create_token VARCHAR(64) DEFAULT NULL,
            summary VARCHAR(500) NOT NULL,
            body LONGTEXT NOT NULL,
            status VARCHAR(32) NOT NULL,
            published_at DATETIME DEFAULT NULL,
            unpublished_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            version INT UNSIGNED DEFAULT 0 NOT NULL,
            UNIQUE INDEX uniq_blog_post_slug (slug),
            UNIQUE INDEX uniq_blog_post_create_token (create_token),
            INDEX idx_blog_post_status_published (status, published_at, id),
            INDEX idx_blog_post_status_updated (status, updated_at, id),
            INDEX idx_blog_post_category (category_id),
            INDEX idx_blog_post_author (author_id),
            INDEX idx_blog_post_last_editor (last_content_editor_id),
            INDEX idx_blog_post_published_by (published_by_id),
            INDEX idx_blog_post_unpublished_by (unpublished_by_id),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');

        $this->addSql('ALTER TABLE blog_categories ADD CONSTRAINT FK_BLOG_CATEGORY_CREATED_BY FOREIGN KEY (created_by_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE blog_posts ADD CONSTRAINT FK_BLOG_POST_CATEGORY FOREIGN KEY (category_id) REFERENCES blog_categories (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE blog_posts ADD CONSTRAINT FK_BLOG_POST_AUTHOR FOREIGN KEY (author_id) REFERENCES users (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE blog_posts ADD CONSTRAINT FK_BLOG_POST_LAST_EDITOR FOREIGN KEY (last_content_editor_id) REFERENCES users (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE blog_posts ADD CONSTRAINT FK_BLOG_POST_PUBLISHED_BY FOREIGN KEY (published_by_id) REFERENCES users (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE blog_posts ADD CONSTRAINT FK_BLOG_POST_UNPUBLISHED_BY FOREIGN KEY (unpublished_by_id) REFERENCES users (id) ON DELETE RESTRICT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE blog_posts DROP FOREIGN KEY FK_BLOG_POST_CATEGORY');
        $this->addSql('ALTER TABLE blog_posts DROP FOREIGN KEY FK_BLOG_POST_AUTHOR');
        $this->addSql('ALTER TABLE blog_posts DROP FOREIGN KEY FK_BLOG_POST_LAST_EDITOR');
        $this->addSql('ALTER TABLE blog_posts DROP FOREIGN KEY FK_BLOG_POST_PUBLISHED_BY');
        $this->addSql('ALTER TABLE blog_posts DROP FOREIGN KEY FK_BLOG_POST_UNPUBLISHED_BY');
        $this->addSql('ALTER TABLE blog_categories DROP FOREIGN KEY FK_BLOG_CATEGORY_CREATED_BY');
        $this->addSql('DROP TABLE blog_posts');
        $this->addSql('DROP TABLE blog_categories');
    }
}
