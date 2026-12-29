<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\LegalConsentRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * Proof that a user accepted one version of a legal text (terms of use, privacy notice).
 * Rows are only added; a new text version needs a new acceptance.
 */
#[ORM\Entity(repositoryClass: LegalConsentRepository::class)]
#[ORM\Table(name: 'legal_consents')]
#[ORM\UniqueConstraint(name: 'uniq_legal_consent_user_doc_version', columns: ['user_id', 'document_key', 'document_version'])]
class LegalConsent
{
    public const CHANNEL_REGISTRATION = 'kayit_formu';
    public const CHANNEL_RECONSENT = 'yeniden_onay';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(name: 'document_key', length: 40)]
    private string $documentKey;

    #[ORM\Column(name: 'document_version', length: 80)]
    private string $documentVersion;

    #[ORM\Column(name: 'content_digest', length: 64, nullable: true)]
    private ?string $contentDigest;

    #[ORM\Column(length: 24)]
    private string $channel;

    #[ORM\Column(name: 'accepted_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $acceptedAt;

    public function __construct(User $user, string $documentKey, string $documentVersion, ?string $contentDigest, string $channel, \DateTimeImmutable $acceptedAt)
    {
        $this->id = new UuidV7();
        $this->user = $user;
        $this->documentKey = $documentKey;
        $this->documentVersion = $documentVersion;
        $this->contentDigest = $contentDigest;
        $this->channel = $channel;
        $this->acceptedAt = $acceptedAt;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getDocumentKey(): string
    {
        return $this->documentKey;
    }

    public function getDocumentVersion(): string
    {
        return $this->documentVersion;
    }

    public function getContentDigest(): ?string
    {
        return $this->contentDigest;
    }

    public function getChannel(): string
    {
        return $this->channel;
    }

    public function getAcceptedAt(): \DateTimeImmutable
    {
        return $this->acceptedAt;
    }
}
