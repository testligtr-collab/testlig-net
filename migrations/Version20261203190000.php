<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M28-seo: optional per-page search title/description overrides for CMS pages.
 *
 * Both columns are nullable and no values are backfilled: existing pages keep
 * resolving their metadata from the page title and summary exactly as before.
 */
final class Version20261203190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add nullable seo_title/seo_description columns to site_pages for M28-seo per-page SEO overrides.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE site_pages ADD seo_title VARCHAR(70) DEFAULT NULL, ADD seo_description VARCHAR(300) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE site_pages DROP seo_title, DROP seo_description');
    }
}
