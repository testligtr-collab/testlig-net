<?php

declare(strict_types=1);

namespace App\PlatformSettings;

use App\Enum\LearningDocumentStorageProvider;

/**
 * New-file destination. A saved platform choice wins; otherwise the existing environment value stays.
 * Missing cloud configuration never falls back to local.
 */
final class UploadStorageProviderChoice
{
    public function __construct(
        private readonly PlatformSettingsProvider $settings,
        private readonly string $documentEnvProvider,
        private readonly string $questionEnvProvider,
    ) {
    }

    public function forDocuments(): string
    {
        return $this->saved() ?? $this->normalize($this->documentEnvProvider);
    }

    public function forQuestionImages(): string
    {
        $image = $this->settings->getFresh()->imageStorageProvider;
        if (\is_string($image) && '' !== $image) {
            return $this->normalize($image);
        }

        return $this->saved() ?? $this->normalize($this->questionEnvProvider);
    }

    /** null = automatic (R2 when set up, else Bunny); "local" = server only. */
    public function forBackups(): ?string
    {
        $backup = $this->settings->getFresh()->backupStorageProvider;

        return \is_string($backup) && '' !== $backup ? $this->normalize($backup) : null;
    }

    public function saved(): ?string
    {
        $saved = $this->settings->getFresh()->uploadStorageProvider;
        if (!\is_string($saved) || '' === $saved) {
            return null;
        }

        return $this->normalize($saved);
    }

    private function normalize(string $provider): string
    {
        $provider = strtolower(trim($provider));
        if ('' === $provider) {
            return LearningDocumentStorageProvider::Local->value;
        }

        return $provider;
    }
}
