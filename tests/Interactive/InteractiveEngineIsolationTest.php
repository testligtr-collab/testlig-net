<?php

declare(strict_types=1);

namespace App\Tests\Interactive;

use PHPUnit\Framework\TestCase;

/**
 * Engines are reviewed as code. They must stay offline: no network, storage, or cookies.
 * JavaScript line comments and the SVG namespace are not external URLs.
 */
final class InteractiveEngineIsolationTest extends TestCase
{
    public function testEnginesDoNotReachTheNetworkOrBrowserStorage(): void
    {
        $root = \dirname(__DIR__, 2).\DIRECTORY_SEPARATOR.'resources'.\DIRECTORY_SEPARATOR.'interactive'.\DIRECTORY_SEPARATOR.'engines';
        $files = array_merge(
            glob($root.\DIRECTORY_SEPARATOR.'game'.\DIRECTORY_SEPARATOR.'*.html') ?: [],
            glob($root.\DIRECTORY_SEPARATOR.'sim'.\DIRECTORY_SEPARATOR.'*.html') ?: [],
        );
        self::assertCount(13, glob($root.\DIRECTORY_SEPARATOR.'game'.\DIRECTORY_SEPARATOR.'*.html') ?: []);
        self::assertCount(67, glob($root.\DIRECTORY_SEPARATOR.'sim'.\DIRECTORY_SEPARATOR.'*.html') ?: []);

        foreach ($files as $file) {
            $html = file_get_contents($file);
            self::assertIsString($html, $file);
            $scan = str_replace('http://www.w3.org/2000/svg', '', $html);
            $scan = preg_replace('/(^|[^:])\/\/.*$/m', '$1', $scan) ?? $scan;
            foreach (['http://', 'https://', 'fetch(', 'XMLHttpRequest', 'localStorage', 'document.cookie'] as $needle) {
                self::assertStringNotContainsString($needle, $scan, $file.' contains '.$needle);
            }
            self::assertDoesNotMatchRegularExpression('/(^|[\s"\'=(])\/\//', $scan, $file.' contains a protocol-relative URL');
        }
    }

    public function testEveryGameEngineHasExactlyOneDataSlot(): void
    {
        $root = \dirname(__DIR__, 2).\DIRECTORY_SEPARATOR.'resources'.\DIRECTORY_SEPARATOR.'interactive'.\DIRECTORY_SEPARATOR.'engines';
        foreach (glob($root.\DIRECTORY_SEPARATOR.'game'.\DIRECTORY_SEPARATOR.'*.html') ?: [] as $file) {
            $html = (string) file_get_contents($file);
            self::assertSame(1, substr_count($html, 'id="testlig-game-data"'), $file.' must have exactly one game data slot');
        }
    }
}
