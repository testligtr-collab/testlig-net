<?php

declare(strict_types=1);

namespace App\Contact;

/**
 * Resolved public contact/support channels after reading the saved record.
 *
 * Help link fields are populated only while the referenced CMS page remains
 * published; an unpublished or missing page leaves the help link empty without
 * dropping a still-valid support email.
 */
final readonly class ResolvedContactSupport
{
    /**
     * @param array{support_email: string, description: string, help_page_id: string} $stored
     */
    public function __construct(
        public string $supportEmail,
        public string $description,
        public ?string $helpPageUrl,
        public ?string $helpPageTitle,
        public array $stored,
        public int $version,
        public bool $hasSavedRecord,
        public ?\DateTimeImmutable $updatedAt,
    ) {
    }

    public function hasSupportEmail(): bool
    {
        return '' !== $this->supportEmail;
    }

    public function hasHelpLink(): bool
    {
        return null !== $this->helpPageUrl && '' !== $this->helpPageUrl;
    }

    public function isEmpty(): bool
    {
        return !$this->hasSupportEmail() && !$this->hasHelpLink() && '' === $this->description;
    }

    public function isCustomActive(): bool
    {
        return $this->hasSavedRecord;
    }
}
