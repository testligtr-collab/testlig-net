<?php

declare(strict_types=1);

namespace App\Entity;

use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * M01 deneme üyeliği: one row. When enabled, a self-registered student who finishes the first setup
 * gets one time-limited license of the chosen individual package. Licenses are created in the name of
 * the SuperAdmin who turned the trial on (configuredBy).
 */
#[ORM\Entity]
#[ORM\Table(name: 'trial_settings')]
class TrialSettings
{
    public const KEY = 'default';
    public const MIN_DAYS = 1;
    public const MAX_DAYS = 30;

    #[ORM\Id]
    #[ORM\Column(name: 'settings_key', length: 16)]
    private string $settingsKey = self::KEY;

    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    private bool $enabled = false;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'package_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?AccessPackage $package = null;

    #[ORM\Column(type: Types::SMALLINT, options: ['default' => 7])]
    private int $days = 7;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'configured_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $configuredBy = null;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $updatedAt = null;

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function getPackage(): ?AccessPackage
    {
        return $this->package;
    }

    public function getDays(): int
    {
        return $this->days;
    }

    public function getConfiguredBy(): ?User
    {
        return $this->configuredBy;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function update(bool $enabled, ?AccessPackage $package, int $days, User $actor, \DateTimeImmutable $now): void
    {
        $this->enabled = $enabled;
        $this->package = $package;
        $this->days = max(self::MIN_DAYS, min(self::MAX_DAYS, $days));
        $this->configuredBy = $actor;
        $this->updatedAt = UtcInstant::ensure($now);
    }
}
