<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230203000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Veli takibi: öğrencinin açtığı / indirdiği dokümanlar (student_document_reads)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE student_document_reads (first_opened_at DATETIME NOT NULL, last_opened_at DATETIME NOT NULL, open_count INT UNSIGNED NOT NULL, downloaded_at DATETIME DEFAULT NULL, user_id BINARY(16) NOT NULL, asset_id BINARY(16) NOT NULL, INDEX IDX_B6033878A76ED395 (user_id), INDEX IDX_B60338785DA1941 (asset_id), INDEX idx_student_document_reads_user_opened (user_id, last_opened_at), PRIMARY KEY (user_id, asset_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE student_document_reads ADD CONSTRAINT FK_B6033878A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE student_document_reads ADD CONSTRAINT FK_B60338785DA1941 FOREIGN KEY (asset_id) REFERENCES learning_document_assets (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE student_document_reads DROP FOREIGN KEY FK_B6033878A76ED395');
        $this->addSql('ALTER TABLE student_document_reads DROP FOREIGN KEY FK_B60338785DA1941');
        $this->addSql('DROP TABLE student_document_reads');
    }
}
