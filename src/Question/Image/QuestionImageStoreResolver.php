<?php

declare(strict_types=1);

namespace App\Question\Image;

use App\Enum\StoredMediaStorageProvider;
use App\Exception\QuestionException;
use App\LearningContent\Document\BunnyStorageConfiguration;
use App\LearningContent\Document\R2Configuration;
use App\PlatformSettings\UploadStorageProviderChoice;

final class QuestionImageStoreResolver
{
    public function __construct(
        private readonly QuestionImageByteStore $local,
        private readonly BunnyQuestionImageClient $bunny,
        private readonly BunnyStorageConfiguration $configuration,
        private readonly string $uploadProvider,
        private readonly ?UploadStorageProviderChoice $choice = null,
        private readonly ?R2QuestionImageClient $r2 = null,
        private readonly ?R2Configuration $r2Configuration = null,
    ) {
    }

    public function store(): QuestionImageByteStore
    {
        return $this->storeFor($this->provider());
    }

    public function provider(): StoredMediaStorageProvider
    {
        $provider = null !== $this->choice ? $this->choice->forQuestionImages() : strtolower(trim($this->uploadProvider));
        if ('' === $provider || 'local' === $provider) {
            return StoredMediaStorageProvider::Local;
        }
        if ('bunny' === $provider) {
            if (!$this->configuration->isReady()) {
                throw QuestionException::imageRejected('question_image_store');
            }

            return StoredMediaStorageProvider::Bunny;
        }
        if ('r2' === $provider) {
            $this->r2Store();

            return StoredMediaStorageProvider::R2;
        }

        throw QuestionException::imageRejected('question_image_store');
    }

    public function storeFor(StoredMediaStorageProvider $provider): QuestionImageByteStore
    {
        if (StoredMediaStorageProvider::Local === $provider) {
            return $this->local;
        }
        if (StoredMediaStorageProvider::Bunny === $provider) {
            if (!$this->configuration->isReady()) {
                throw QuestionException::imageRejected('question_image_store');
            }

            return $this->bunny;
        }
        if (StoredMediaStorageProvider::R2 === $provider) {
            return $this->r2Store();
        }

        throw QuestionException::imageRejected('question_image_store');
    }

    private function r2Store(): R2QuestionImageClient
    {
        if (!$this->r2 instanceof R2QuestionImageClient || !$this->r2Configuration instanceof R2Configuration || !$this->r2Configuration->isReady()) {
            throw QuestionException::imageRejected('question_image_store');
        }

        return $this->r2;
    }
}
