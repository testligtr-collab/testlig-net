<?php

declare(strict_types=1);

namespace App\Entity;

use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * M02 Hotmail/Outlook ile giriş: the single settings row. The client secret is stored only encrypted
 * (StorageCredentialCipher, APP_SECRET-derived key) and is never shown again after saving.
 */
#[ORM\Entity]
#[ORM\Table(name: 'microsoft_login_settings')]
class MicrosoftLoginSettings
{
    public const KEY = 'default';

    #[ORM\Id]
    #[ORM\Column(name: 'settings_key', length: 16)]
    private string $key = self::KEY;

    #[ORM\Column]
    private bool $enabled = false;

    #[ORM\Column(name: 'client_id', length: 255)]
    private string $clientId = '';

    #[ORM\Column(name: 'client_secret_cipher', type: Types::TEXT, nullable: true)]
    private ?string $clientSecretCipher = null;

    #[ORM\Column(name: 'secret_last4', length: 8, nullable: true)]
    private ?string $secretLast4 = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'updated_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $updatedBy = null;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $updatedAt = null;

    public function update(bool $enabled, string $clientId, ?string $secretCipher, ?string $secretLast4, User $by, \DateTimeImmutable $now): void
    {
        $this->enabled = $enabled;
        $this->clientId = $clientId;
        if (null !== $secretCipher) {
            $this->clientSecretCipher = $secretCipher;
            $this->secretLast4 = $secretLast4;
        }
        $this->updatedBy = $by;
        $this->updatedAt = UtcInstant::ensure($now);
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function getClientId(): string
    {
        return $this->clientId;
    }

    public function getClientSecretCipher(): ?string
    {
        return $this->clientSecretCipher;
    }

    public function getSecretLast4(): ?string
    {
        return $this->secretLast4;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
