<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230233000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Öğretmen: sınıfım için içerik (teacher_class_posts, teacher_class_post_classrooms)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE teacher_class_posts (id BINARY(16) NOT NULL, title VARCHAR(160) NOT NULL, kind VARCHAR(16) NOT NULL, provider VARCHAR(16) DEFAULT NULL, provider_video_id VARCHAR(32) DEFAULT NULL, body LONGTEXT DEFAULT NULL, archived_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, institution_id BINARY(16) NOT NULL, author_id BINARY(16) NOT NULL, INDEX IDX_B8D6278610405986 (institution_id), INDEX IDX_B8D62786F675F31B (author_id), INDEX idx_teacher_class_posts_author (author_id, created_at), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE teacher_class_post_classrooms (post_id BINARY(16) NOT NULL, classroom_id BINARY(16) NOT NULL, INDEX IDX_C71CA8A24B89032C (post_id), INDEX IDX_C71CA8A26278D5A8 (classroom_id), PRIMARY KEY (post_id, classroom_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE teacher_class_posts ADD CONSTRAINT FK_B8D6278610405986 FOREIGN KEY (institution_id) REFERENCES institutions (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE teacher_class_posts ADD CONSTRAINT FK_B8D62786F675F31B FOREIGN KEY (author_id) REFERENCES users (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE teacher_class_post_classrooms ADD CONSTRAINT FK_C71CA8A24B89032C FOREIGN KEY (post_id) REFERENCES teacher_class_posts (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE teacher_class_post_classrooms ADD CONSTRAINT FK_C71CA8A26278D5A8 FOREIGN KEY (classroom_id) REFERENCES classrooms (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE teacher_class_post_classrooms DROP FOREIGN KEY FK_C71CA8A24B89032C');
        $this->addSql('ALTER TABLE teacher_class_post_classrooms DROP FOREIGN KEY FK_C71CA8A26278D5A8');
        $this->addSql('ALTER TABLE teacher_class_posts DROP FOREIGN KEY FK_B8D6278610405986');
        $this->addSql('ALTER TABLE teacher_class_posts DROP FOREIGN KEY FK_B8D62786F675F31B');
        $this->addSql('DROP TABLE teacher_class_post_classrooms');
        $this->addSql('DROP TABLE teacher_class_posts');
    }
}
