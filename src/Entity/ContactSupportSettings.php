<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\ContactSupportSettingsRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * Persisted public contact/support channel settings shown to anonymous visitors.
 *
 * Stores only the public support email, an optional plain-text description, and
 * an optional published CMS page id used as the help link target. A missing row
 * means the visitor page shows a safe empty state. SMTP, account, and login
 * emails are never derived from this record.
 */
#[ORM\Entity(repositoryClass: ContactSupportSettingsRepository::class)]
#[ORM\Table(name: 'contact_support_settings')]
#[ORM\UniqueConstraint(name: 'uniq_contact_support_settings_key', columns: ['settings_key'])]
#[ORM\Index(name: 'idx_contact_support_settings_updated_by', columns: ['updated_by_id'])]
class ContactSupportSettings
{
    public const DEFAULT_KEY = 'contact';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\Column(name: 'settings_key', length: 32)]
    private string $settingsKey;

    /**
     * @var array{support_email: string, description: string, help_page_id: string}
     */
    #[ORM\Column(name: 'contact_config', type: Types::JSON)]
    private array $contactConfig;

    #[ORM\Column(type: Types::INTEGER, options: ['unsigned' => true, 'default' => 0])]
    private int $version = 0;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'updated_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $updatedBy;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    /**
     * @param array{support_email: string, description: string, help_page_id: string} $contactConfig
     */
    private function __construct(
        array $contactConfig,
        User $updatedBy,
        \DateTimeImmutable $now,
        int $version,
    ) {
        $this->id = new UuidV7();
        $this->settingsKey = self::DEFAULT_KEY;
        $this->contactConfig = $contactConfig;
        $this->updatedBy = $updatedBy;
        $this->createdAt = $now;
        $this->updatedAt = $now;
        $this->version = $version;
    }

    /**
     * @param array{support_email: string, description: string, help_page_id: string} $contactConfig
     */
    public static function createDefault(array $contactConfig, User $actor, \DateTimeImmutable $now): self
    {
        return new self($contactConfig, $actor, $now, 1);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getSettingsKey(): string
    {
        return $this->settingsKey;
    }

    /**
     * @return array{support_email: string, description: string, help_page_id: string}
     */
    public function getContactConfig(): array
    {
        return $this->contactConfig;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    public function getUpdatedBy(): ?User
    {
        return $this->updatedBy;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
