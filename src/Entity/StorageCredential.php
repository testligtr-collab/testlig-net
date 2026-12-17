<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * One encrypted storage connection field. The plaintext secret is never stored or rendered.
 */
#[ORM\Entity]
#[ORM\Table(name: 'storage_credential')]
#[ORM\Index(name: 'idx_storage_credential_updated_by', columns: ['updated_by_id'])]
class StorageCredential
{
    #[ORM\Id]
    #[ORM\Column(length: 16)]
    private string $provider;

    #[ORM\Id]
    #[ORM\Column(name: 'field_name', length: 32)]
    private string $fieldName;

    #[ORM\Column(name: 'encrypted_value', type: Types::TEXT)]
    private string $encryptedValue;

    #[ORM\Column(length: 4, nullable: true)]
    private ?string $last4;

    #[ORM\Column]
    private int $version;

    #[ORM\Column(name: 'updated_by_id', type: UuidType::NAME, nullable: true)]
    private ?Uuid $updatedById;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        string $provider,
        string $fieldName,
        string $encryptedValue,
        ?string $last4,
        int $version,
        ?Uuid $updatedById,
        \DateTimeImmutable $updatedAt,
    ) {
        $this->provider = $provider;
        $this->fieldName = $fieldName;
        $this->encryptedValue = $encryptedValue;
        $this->last4 = $last4;
        $this->version = $version;
        $this->updatedById = $updatedById;
        $this->updatedAt = $updatedAt;
    }
}
