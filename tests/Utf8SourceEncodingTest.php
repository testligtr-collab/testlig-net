<?php

declare(strict_types=1);

namespace App\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * Guards against Windows-1254 / broken re-saves that silently corrupt Turkish copy.
 */
final class Utf8SourceEncodingTest extends TestCase
{
    private const ROOTS = ['templates', 'src', 'assets'];

    private const TEXT_EXTENSIONS = [
        'twig', 'php', 'js', 'css', 'ts', 'tsx', 'json', 'yaml', 'yml', 'md', 'html', 'svg', 'txt', 'map',
    ];

    public function testSourceTreesAreValidUtf8(): void
    {
        $root = \dirname(__DIR__);
        $invalid = [];

        foreach (self::ROOTS as $relative) {
            $dir = $root.\DIRECTORY_SEPARATOR.$relative;
            if (!is_dir($dir)) {
                continue;
            }

            $finder = (new Finder())
                ->files()
                ->in($dir)
                ->ignoreDotFiles(true)
                ->exclude(['vendor', 'node_modules', 'fonts']);

            foreach (self::TEXT_EXTENSIONS as $ext) {
                $finder->name('*.'.$ext);
            }

            foreach ($finder as $file) {
                $bytes = $file->getContents();
                if ('' === $bytes) {
                    continue;
                }
                if (false === mb_check_encoding($bytes, 'UTF-8')) {
                    $invalid[] = $file->getRelativePathname();
                }
            }
        }

        self::assertSame([], $invalid, 'Invalid UTF-8 in: '.implode(', ', $invalid));
    }
}
