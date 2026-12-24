<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Görev 85 PR B: WhatsApp admin fields on Tigi settings. Meta keys are not stored.
 */
final class Version20261224050000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add WhatsApp admin fields to tigi_settings';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE tigi_settings ADD whatsapp_number VARCHAR(20) DEFAULT \'\' NOT NULL, ADD whatsapp_button_enabled TINYINT DEFAULT 0 NOT NULL, ADD whatsapp_tigi_enabled TINYINT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE tigi_settings DROP whatsapp_number, DROP whatsapp_button_enabled, DROP whatsapp_tigi_enabled');
    }
}
