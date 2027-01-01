<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Kurum ile okul listesindeki okul kaydı arasında bire bir bağlantı (institutions.school_location_id).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE institutions ADD school_location_id BINARY(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE institutions ADD CONSTRAINT FK_CB544664554B133E FOREIGN KEY (school_location_id) REFERENCES locations (id) ON DELETE SET NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_institutions_school_location ON institutions (school_location_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE institutions DROP FOREIGN KEY FK_CB544664554B133E');
        $this->addSql('DROP INDEX uniq_institutions_school_location ON institutions');
        $this->addSql('ALTER TABLE institutions DROP school_location_id');
    }
}
