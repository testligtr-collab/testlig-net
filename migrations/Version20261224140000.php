<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M08: student topic progress (last opened topic, finished topics).
 */
final class Version20261224140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add student_topic_progress';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE student_topic_progress (topic_id VARCHAR(36) NOT NULL, subject_slug VARCHAR(120) NOT NULL, unit_slug VARCHAR(160) NOT NULL, topic_slug VARCHAR(160) NOT NULL, topic_name VARCHAR(200) NOT NULL, subject_name VARCHAR(120) NOT NULL, first_seen_at DATETIME NOT NULL, last_seen_at DATETIME NOT NULL, completed_at DATETIME DEFAULT NULL, user_id BINARY(16) NOT NULL, INDEX IDX_C3D25DFBA76ED395 (user_id), INDEX idx_stp_user_seen (user_id, last_seen_at), PRIMARY KEY (user_id, topic_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE student_topic_progress ADD CONSTRAINT FK_C3D25DFBA76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE student_topic_progress');
    }
}
