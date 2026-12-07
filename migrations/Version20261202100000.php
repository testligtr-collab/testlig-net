<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M29-cms: managed general site pages (draft/published/unpublished) with a unique
 * slug, optimistic-lock version and audit-friendly actor references.
 *
 * Intentionally inserts NO default rows; legal pages stay code-fixed and untouched.
 */
final class Version20261202100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create site_pages table for M29-cms managed general site pages.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE site_pages (
            id BINARY(16) NOT NULL,
            author_id BINARY(16) NOT NULL,
            last_editor_id BINARY(16) NOT NULL,
            published_by_id BINARY(16) DEFAULT NULL,
            unpublished_by_id BINARY(16) DEFAULT NULL,
            title VARCHAR(180) NOT NULL,
            slug VARCHAR(80) NOT NULL,
            create_token VARCHAR(64) DEFAULT NULL,
            summary VARCHAR(500) NOT NULL,
            body LONGTEXT NOT NULL,
            status VARCHAR(32) NOT NULL,
            published_at DATETIME DEFAULT NULL,
            unpublished_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            version INT UNSIGNED DEFAULT 0 NOT NULL,
            UNIQUE INDEX uniq_site_page_slug (slug),
            UNIQUE INDEX uniq_site_page_create_token (create_token),
            INDEX idx_site_page_status_published (status, published_at, id),
            INDEX idx_site_page_status_updated (status, updated_at, id),
            INDEX idx_site_page_author (author_id),
            INDEX idx_site_page_last_editor (last_editor_id),
            INDEX idx_site_page_published_by (published_by_id),
            INDEX idx_site_page_unpublished_by (unpublished_by_id),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');

        $this->addSql('ALTER TABLE site_pages ADD CONSTRAINT FK_SITE_PAGE_AUTHOR FOREIGN KEY (author_id) REFERENCES users (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE site_pages ADD CONSTRAINT FK_SITE_PAGE_LAST_EDITOR FOREIGN KEY (last_editor_id) REFERENCES users (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE site_pages ADD CONSTRAINT FK_SITE_PAGE_PUBLISHED_BY FOREIGN KEY (published_by_id) REFERENCES users (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE site_pages ADD CONSTRAINT FK_SITE_PAGE_UNPUBLISHED_BY FOREIGN KEY (unpublished_by_id) REFERENCES users (id) ON DELETE RESTRICT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE site_pages DROP FOREIGN KEY FK_SITE_PAGE_AUTHOR');
        $this->addSql('ALTER TABLE site_pages DROP FOREIGN KEY FK_SITE_PAGE_LAST_EDITOR');
        $this->addSql('ALTER TABLE site_pages DROP FOREIGN KEY FK_SITE_PAGE_PUBLISHED_BY');
        $this->addSql('ALTER TABLE site_pages DROP FOREIGN KEY FK_SITE_PAGE_UNPUBLISHED_BY');
        $this->addSql('DROP TABLE site_pages');
    }
}
