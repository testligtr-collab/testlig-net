<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'X02 aralıklı tekrar: student_mistake_reviews';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE student_mistake_reviews (item_key VARCHAR(64) NOT NULL, wrong_retries SMALLINT UNSIGNED NOT NULL, next_review_at DATETIME NOT NULL, user_id BINARY(16) NOT NULL, INDEX IDX_E10DC109A76ED395 (user_id), PRIMARY KEY (user_id, item_key)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE student_mistake_reviews ADD CONSTRAINT FK_E10DC109A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE student_mistake_reviews');
    }
}
