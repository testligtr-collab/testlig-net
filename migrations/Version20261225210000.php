<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'M07 profil onayı: teacher_professional_profiles.verified_at / verified_by_id';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE teacher_professional_profiles ADD verified_at DATETIME DEFAULT NULL, ADD verified_by_id BINARY(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE teacher_professional_profiles ADD CONSTRAINT FK_F5E42B9B69F4B775 FOREIGN KEY (verified_by_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_F5E42B9B69F4B775 ON teacher_professional_profiles (verified_by_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE teacher_professional_profiles DROP FOREIGN KEY FK_F5E42B9B69F4B775');
        $this->addSql('DROP INDEX IDX_F5E42B9B69F4B775 ON teacher_professional_profiles');
        $this->addSql('ALTER TABLE teacher_professional_profiles DROP verified_at, DROP verified_by_id');
    }
}
