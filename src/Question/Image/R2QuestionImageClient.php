<?php

declare(strict_types=1);

namespace App\Question\Image;

use App\Exception\QuestionException;
use App\LearningContent\Document\R2Configuration;
use App\LearningContent\Document\R2ObjectClient;
use App\Question\Image\Scan\QuestionImageBoundedCopy;
use App\Question\Image\Scan\QuestionImageScanCopy;
use Psr\Log\LoggerInterface;

/**
 * Private question images on Cloudflare R2 (Hüseyin, 31.12.2026: "R2 ile devam"). Same private
 * bucket as the PDFs, keys under "question-images/". No public or presigned URL.
 */
final class R2QuestionImageClient implements QuestionImageByteStore
{
    public const PREFIX = 'question-images/';
    private readonly QuestionImageBoundedCopy $copies;

    public function __construct(
        private readonly R2ObjectClient $client,
        private readonly R2Configuration $configuration,
        private readonly LoggerInterface $logger,
        ?string $scanDirectory = null,
    ) {
        $this->copies = new QuestionImageBoundedCopy($scanDirectory ?? sys_get_temp_dir().\DIRECTORY_SEPARATOR.'testlig-question-image-scans');
    }

    public function write(string $storageKey, string $bytes, string $mimeType, string $sha256): void
    {
        if (!\in_array($mimeType, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw QuestionException::imageRejected('question_image_type');
        }
        if (!hash_equals(hash('sha256', $bytes), $sha256)) {
            throw QuestionException::imageRejected('question_image_store');
        }
        try {
            $this->client->putPrivate($this->objectKey($storageKey), $bytes, $mimeType);
        } catch (QuestionException $exception) {
            throw $exception;
        } catch (\Throwable) {
            throw QuestionException::imageRejected('question_image_store');
        }
    }

    public function read(string $storageKey, int $maxBytes): QuestionImageScanCopy
    {
        $key = $this->objectKey($storageKey);
        try {
            return $this->copies->write($maxBytes, function (callable $sink) use ($key, $maxBytes): void {
                foreach ($this->client->readPrivate($key, $maxBytes) as $chunk) {
                    if ('' !== $chunk) {
                        $sink($chunk);
                    }
                }
            });
        } catch (QuestionException $exception) {
            throw $exception;
        } catch (\Throwable) {
            throw QuestionException::imageRejected('question_image_store');
        }
    }

    public function deleteQuietly(string $storageKey): void
    {
        try {
            $this->client->delete($this->objectKey($storageKey));
        } catch (\Throwable) {
            $this->logger->error('question_image.cleanup_failed');
        }
    }

    private function objectKey(string $storageKey): string
    {
        QuestionImageObjectKey::assert($storageKey);
        if (!$this->configuration->isReady()) {
            throw QuestionException::imageRejected('question_image_store');
        }

        return self::PREFIX.$storageKey;
    }
}
