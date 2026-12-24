<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Görev 85 PR A: Tigi knowledge-base tables. Seed is a separate dry-run command.
 */
final class Version20261224030000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create tigi_answers, tigi_chips, and tigi_settings';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE tigi_answers (id BINARY(16) NOT NULL, source_id VARCHAR(64) NOT NULL, section VARCHAR(16) NOT NULL, channel VARCHAR(16) NOT NULL, question VARCHAR(180) NOT NULL, keywords JSON NOT NULL, answer TEXT NOT NULL, buttons JSON NOT NULL, position INT NOT NULL, active TINYINT NOT NULL, needs_review TINYINT NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, created_by_id BINARY(16) DEFAULT NULL, updated_by_id BINARY(16) DEFAULT NULL, INDEX idx_tigi_answer_section_position (section, position, id), INDEX idx_tigi_answer_created_by (created_by_id), INDEX idx_tigi_answer_updated_by (updated_by_id), UNIQUE INDEX uniq_tigi_answer_source (source_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE tigi_chips (id BINARY(16) NOT NULL, section VARCHAR(16) NOT NULL, label VARCHAR(80) NOT NULL, position INT NOT NULL, created_at DATETIME NOT NULL, UNIQUE INDEX uniq_tigi_chip_section_label (section, label), UNIQUE INDEX uniq_tigi_chip_section_position (section, position), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE tigi_settings (id BINARY(16) NOT NULL, settings_key VARCHAR(32) NOT NULL, enabled TINYINT NOT NULL, greeting_text VARCHAR(500) NOT NULL, unknown_text VARCHAR(500) NOT NULL, off_topic_text VARCHAR(500) NOT NULL, personal_warning_text VARCHAR(500) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, updated_by_id BINARY(16) DEFAULT NULL, INDEX idx_tigi_settings_updated_by (updated_by_id), UNIQUE INDEX uniq_tigi_settings_key (settings_key), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE tigi_answers ADD CONSTRAINT FK_F54104BDB03A8386 FOREIGN KEY (created_by_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE tigi_answers ADD CONSTRAINT FK_F54104BD896DBBDE FOREIGN KEY (updated_by_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE tigi_settings ADD CONSTRAINT FK_B9535B03896DBBDE FOREIGN KEY (updated_by_id) REFERENCES users (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE tigi_answers DROP FOREIGN KEY FK_F54104BDB03A8386');
        $this->addSql('ALTER TABLE tigi_answers DROP FOREIGN KEY FK_F54104BD896DBBDE');
        $this->addSql('ALTER TABLE tigi_settings DROP FOREIGN KEY FK_B9535B03896DBBDE');
        $this->addSql('DROP TABLE tigi_answers');
        $this->addSql('DROP TABLE tigi_chips');
        $this->addSql('DROP TABLE tigi_settings');
    }
}
