<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'X01 puanlama ölçütü: homework_definitions.rubric, homework_evaluations.rubric_scores';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE homework_definitions ADD rubric JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE homework_evaluations ADD rubric_scores JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE homework_definitions DROP rubric');
        $this->addSql('ALTER TABLE homework_evaluations DROP rubric_scores');
    }
}
