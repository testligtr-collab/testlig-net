<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Görev 85 PR C: user hide flags and per-account Tigi visibility.
 */
final class Version20261224075000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add Tigi hide settings and user_tigi_preferences';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE tigi_settings ADD allow_user_hide TINYINT DEFAULT 1 NOT NULL, ADD mobile_hidden_default TINYINT DEFAULT 0 NOT NULL');
        $this->addSql('CREATE TABLE user_tigi_preferences (user_id BINARY(16) NOT NULL, show_tigi TINYINT NOT NULL, show_whatsapp TINYINT NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (user_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE user_tigi_preferences ADD CONSTRAINT FK_USER_TIGI_PREFERENCES_USER FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE user_tigi_preferences DROP FOREIGN KEY FK_USER_TIGI_PREFERENCES_USER');
        $this->addSql('DROP TABLE user_tigi_preferences');
        $this->addSql('ALTER TABLE tigi_settings DROP allow_user_hide, DROP mobile_hidden_default');
    }
}
