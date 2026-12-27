<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M28-seo: optional per-content search and Open Graph overrides.
 *
 * All columns are nullable and no values are backfilled: empty fields keep
 * resolving to the existing automatic title, summary and Open Graph tags.
 */
final class Version20261226230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add nullable SEO/OG columns to news_articles, site_pages and catalog_subjects.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE news_articles ADD seo_title VARCHAR(70) DEFAULT NULL, ADD seo_description VARCHAR(300) DEFAULT NULL, ADD og_title VARCHAR(95) DEFAULT NULL, ADD og_description VARCHAR(300) DEFAULT NULL');
        $this->addSql('ALTER TABLE site_pages ADD og_title VARCHAR(95) DEFAULT NULL, ADD og_description VARCHAR(300) DEFAULT NULL');
        $this->addSql('ALTER TABLE catalog_subjects ADD seo_title VARCHAR(70) DEFAULT NULL, ADD seo_description VARCHAR(300) DEFAULT NULL, ADD og_title VARCHAR(95) DEFAULT NULL, ADD og_description VARCHAR(300) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE news_articles DROP seo_title, DROP seo_description, DROP og_title, DROP og_description');
        $this->addSql('ALTER TABLE site_pages DROP og_title, DROP og_description');
        $this->addSql('ALTER TABLE catalog_subjects DROP seo_title, DROP seo_description, DROP og_title, DROP og_description');
    }
}
