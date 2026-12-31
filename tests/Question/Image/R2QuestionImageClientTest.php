<?php

declare(strict_types=1);

namespace App\Tests\Question\Image;

use App\Enum\StoredMediaStorageProvider;
use App\Exception\QuestionException;
use App\LearningContent\Document\BunnyStorageConfiguration;
use App\LearningContent\Document\R2Configuration;
use App\LearningContent\Document\R2ObjectClient;
use App\Question\Image\BunnyQuestionImageClient;
use App\Question\Image\QuestionImageByteStore;
use App\Question\Image\QuestionImageStoreResolver;
use App\Question\Image\R2QuestionImageClient;
use App\Question\Image\Scan\QuestionImageScanCopy;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;

final class R2QuestionImageClientTest extends TestCase
{
    private const KEY = 'media/platform/image/0b5d2f4e-1c3a-4e6b-9a7d-2f1e3c4b5a6d/0123456789abcdef';

    public function testWritesReadsAndDeletesUnderThePrivatePrefix(): void
    {
        $fake = new MemoryR2Client();
        $client = new R2QuestionImageClient($fake, $this->configuration(true), new NullLogger(), sys_get_temp_dir());
        $bytes = "\x89PNG\r\n\x1a\nfake-image-bytes";

        $client->write(self::KEY, $bytes, 'image/png', hash('sha256', $bytes));
        self::assertSame(['question-images/'.self::KEY], array_keys($fake->objects));
        self::assertSame('image/png', $fake->lastContentType);

        $copy = $client->read(self::KEY, 1024);
        self::assertSame(hash('sha256', $bytes), $copy->sha256());
        self::assertSame(\strlen($bytes), $copy->byteSize());
        $copy->delete();

        $client->deleteQuietly(self::KEY);
        self::assertSame([], $fake->objects);
    }

    public function testRejectsWrongTypeBadChecksumBadKeyAndMissingConfiguration(): void
    {
        $fake = new MemoryR2Client();
        $client = new R2QuestionImageClient($fake, $this->configuration(true), new NullLogger(), sys_get_temp_dir());
        foreach ([
            static fn () => $client->write(self::KEY, 'x', 'image/gif', hash('sha256', 'x')),
            static fn () => $client->write(self::KEY, 'x', 'image/png', hash('sha256', 'y')),
            static fn () => $client->write('../etc/passwd', 'x', 'image/png', hash('sha256', 'x')),
            fn () => (new R2QuestionImageClient($fake, $this->configuration(false), new NullLogger(), sys_get_temp_dir()))->write(self::KEY, 'x', 'image/png', hash('sha256', 'x')),
            static fn () => $client->read(self::KEY, 1024),
        ] as $attempt) {
            try {
                $attempt();
                self::fail('Expected a rejection.');
            } catch (QuestionException) {
            }
        }
        self::assertSame([], $fake->objects);
    }

    public function testResolverUsesR2OnlyWhenConfigured(): void
    {
        $local = new class implements QuestionImageByteStore {
            public function write(string $storageKey, string $bytes, string $mimeType, string $sha256): void
            {
            }

            public function read(string $storageKey, int $maxBytes): QuestionImageScanCopy
            {
                throw new \LogicException('not used');
            }

            public function deleteQuietly(string $storageKey): void
            {
            }
        };
        $bunnyConfig = new BunnyStorageConfiguration('', '', BunnyStorageConfiguration::ENDPOINT);
        $bunny = new BunnyQuestionImageClient(new MockHttpClient(), $bunnyConfig, new NullLogger());
        $ready = $this->configuration(true);
        $r2 = new R2QuestionImageClient(new MemoryR2Client(), $ready, new NullLogger());

        $resolver = new QuestionImageStoreResolver($local, $bunny, $bunnyConfig, 'r2', null, $r2, $ready);
        self::assertSame(StoredMediaStorageProvider::R2, $resolver->provider());
        self::assertSame($r2, $resolver->store());

        $notReady = new QuestionImageStoreResolver($local, $bunny, $bunnyConfig, 'r2', null, $r2, $this->configuration(false));
        $this->expectException(QuestionException::class);
        $notReady->provider();
    }

    private function configuration(bool $ready): R2Configuration
    {
        return new R2Configuration(
            $ready ? str_repeat('a', 32) : '',
            $ready ? 'access-key' : '',
            $ready ? 'secret-key' : '',
            $ready ? 'testlig-private' : '',
        );
    }
}

final class MemoryR2Client implements R2ObjectClient
{
    /** @var array<string, string> */
    public array $objects = [];

    public string $lastContentType = '';

    public function putPrivate(string $key, string $bytes, string $contentType = 'application/pdf'): void
    {
        $this->objects[$key] = $bytes;
        $this->lastContentType = $contentType;
    }

    public function readPrivate(string $key, int $maxBytes): iterable
    {
        if (!isset($this->objects[$key])) {
            throw new \RuntimeException('missing');
        }
        foreach (str_split($this->objects[$key], 5) as $chunk) {
            yield $chunk;
        }
    }

    public function delete(string $key): void
    {
        unset($this->objects[$key]);
    }
}
