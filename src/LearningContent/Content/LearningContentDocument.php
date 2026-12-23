<?php

declare(strict_types=1);

namespace App\LearningContent\Content;

/**
 * Typed structured content document for learning content revisions.
 *
 * @phpstan-type BlockArray array{
 *     type: string,
 *     text?: string,
 *     level?: int,
 *     items?: list<string>,
 *     latex?: string,
 *     mediaId?: string,
 *     variant?: string,
 *     blocks?: list<array<string, mixed>>
 * }
 */
final class LearningContentDocument
{
    public const SCHEMA_VERSION = 1;
    public const MAX_BLOCKS = 80;
    public const MAX_NESTING = 3;
    public const MAX_TOTAL_CHARS = 50000;
    public const MAX_PAYLOAD_BYTES = 262144;

    /**
     * @param list<array<string, mixed>> $blocks
     * @param array<string, mixed>|null  $interactivePayload
     */
    public function __construct(
        public readonly int $schemaVersion,
        public readonly array $blocks,
        public readonly ?string $engine = null,
        public readonly ?array $interactivePayload = null,
        public readonly bool $interactive = false,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        if (\array_key_exists('engine', $data)) {
            return self::fromInteractive($data);
        }

        $version = $data['schemaVersion'] ?? null;
        $blocks = $data['blocks'] ?? null;
        if (!\is_int($version) || !\is_array($blocks)) {
            throw new \InvalidArgumentException('Invalid learning content document shape.');
        }

        /** @var list<array<string, mixed>> $typedBlocks */
        $typedBlocks = [];
        foreach ($blocks as $block) {
            if (!\is_array($block)) {
                throw new \InvalidArgumentException('Invalid learning content block.');
            }
            $typedBlocks[] = $block;
        }

        return new self($version, $typedBlocks);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        if ($this->interactive) {
            $payload = ['engine' => $this->engine];
            if (\is_string($this->engine) && str_starts_with($this->engine, 'game:')) {
                $payload['data'] = $this->interactivePayload ?? [];
            } else {
                $payload['task'] = $this->interactivePayload;
            }

            return $payload;
        }

        return [
            'schemaVersion' => $this->schemaVersion,
            'blocks' => $this->blocks,
        ];
    }

    public function isInteractive(): bool
    {
        return $this->interactive;
    }

    public static function paragraph(string $text): self
    {
        return new self(self::SCHEMA_VERSION, [
            ['type' => 'paragraph', 'text' => $text],
        ]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function fromInteractive(array $data): self
    {
        $engine = $data['engine'] ?? null;
        if (!\is_string($engine) || '' === $engine) {
            throw new \InvalidArgumentException('Invalid interactive content document shape.');
        }
        $keys = array_keys($data);
        sort($keys);
        if (str_starts_with($engine, 'game:')) {
            if ($keys !== ['data', 'engine'] || !\is_array($data['data'] ?? null)) {
                throw new \InvalidArgumentException('Invalid interactive game document shape.');
            }

            if (array_is_list($data['data'])) {
                throw new \InvalidArgumentException('Invalid interactive game document shape.');
            }

            /** @var array<string, mixed> $gameData */
            $gameData = $data['data'];

            return new self(self::SCHEMA_VERSION, [], $engine, $gameData, true);
        }
        if (str_starts_with($engine, 'sim:')) {
            if ($keys !== ['engine', 'task']) {
                throw new \InvalidArgumentException('Invalid interactive simulation document shape.');
            }
            $rawTask = $data['task'] ?? null;
            if (null === $rawTask) {
                return new self(self::SCHEMA_VERSION, [], $engine, null, true);
            }
            if (!\is_array($rawTask) || array_is_list($rawTask)) {
                throw new \InvalidArgumentException('Invalid interactive simulation document shape.');
            }
            $task = [];
            foreach ($rawTask as $key => $value) {
                if (!\is_string($key)) {
                    throw new \InvalidArgumentException('Invalid interactive simulation document shape.');
                }
                $task[$key] = $value;
            }

            return new self(self::SCHEMA_VERSION, [], $engine, $task, true);
        }

        throw new \InvalidArgumentException('Invalid interactive engine.');
    }
}
