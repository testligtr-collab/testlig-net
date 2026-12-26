<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M29-cms: FAQ, footer links, and homepage featured cards. No default rows.
 */
final class Version20261226130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create site_cms_items for FAQ, footer links, and featured cards';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE site_cms_items (id BINARY(16) NOT NULL, kind VARCHAR(16) NOT NULL, title VARCHAR(180) NOT NULL, body LONGTEXT NOT NULL, href VARCHAR(300) DEFAULT NULL, position INT NOT NULL, status VARCHAR(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, INDEX idx_site_cms_kind_status_pos (kind, status, position, id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE site_cms_items');
    }
}
