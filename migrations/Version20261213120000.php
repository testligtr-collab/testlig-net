<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M32-platform-settings: feature flag states on the single platform_settings row.
 *
 * The column is nullable on purpose: NULL (or a missing key, or corrupt JSON) means every
 * flag is ON, which is today's behaviour, so existing rows need no backfill.
 */
final class Version20261213120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add platform_settings.feature_flags JSON column for M32 feature flags.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE platform_settings ADD feature_flags JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE platform_settings DROP feature_flags');
    }
}
