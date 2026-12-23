<?php

declare(strict_types=1);

namespace App\Interactive;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Repo-owned interactive engines. User or admin HTML is never accepted.
 */
final class InteractiveEngineCatalog
{
    public const MAX_PAYLOAD_BYTES = 65536;

    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    public function enginesDir(): string
    {
        return $this->projectDir.\DIRECTORY_SEPARATOR.'resources'.\DIRECTORY_SEPARATOR.'interactive'.\DIRECTORY_SEPARATOR.'engines';
    }

    public function defaultCatalogDir(): string
    {
        return $this->projectDir.\DIRECTORY_SEPARATOR.'resources'.\DIRECTORY_SEPARATOR.'interactive'.\DIRECTORY_SEPARATOR.'catalog';
    }

    public function exists(string $engine): bool
    {
        return null !== $this->path($engine);
    }

    public function path(string $engine): ?string
    {
        if (1 !== preg_match('/^(game|sim):([a-z0-9]+(?:-[a-z0-9]+)*)$/', $engine, $match)) {
            return null;
        }
        $path = $this->enginesDir().\DIRECTORY_SEPARATOR.$match[1].\DIRECTORY_SEPARATOR.$match[2].'.html';
        if (!is_file($path)) {
            return null;
        }

        return $path;
    }

    public function read(string $engine): string
    {
        $path = $this->path($engine);
        if (null === $path) {
            throw new \InvalidArgumentException('Unknown interactive engine.');
        }
        $html = file_get_contents($path);
        if (!\is_string($html) || '' === $html) {
            throw new \RuntimeException('Interactive engine could not be read.');
        }

        return $html;
    }

    /**
     * @return list<string>
     */
    public function engineIds(string $kind): array
    {
        $dir = $this->enginesDir().\DIRECTORY_SEPARATOR.$kind;
        if (!is_dir($dir)) {
            return [];
        }
        $ids = [];
        foreach (glob($dir.\DIRECTORY_SEPARATOR.'*.html') ?: [] as $file) {
            $ids[] = $kind.':'.basename($file, '.html');
        }
        sort($ids);

        return $ids;
    }
}
