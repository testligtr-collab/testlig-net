<?php

declare(strict_types=1);

namespace App\Tests\Security;

use PHPUnit\Framework\TestCase;

final class TemplateInlineGuardTest extends TestCase
{
    public function testTemplatesDoNotCarryInlineHandlersOrScripts(): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\dirname(__DIR__, 2).'/templates'));
        foreach ($iterator as $file) {
            if (!$file->isFile() || !str_ends_with($file->getPathname(), '.twig')) {
                continue;
            }
            $html = (string) file_get_contents($file->getPathname());
            self::assertDoesNotMatchRegularExpression('/\son(click|submit|load|change|error)=/', $html, $file->getPathname());
            // Only non-executable structured data is allowed: exactly this opening tag, and its JSON is
            // always encoded with JSON_HEX_TAG so a "</script>" inside text cannot close the block.
            $ldJson = substr_count($html, '<script type="application/ld+json">');
            if ($ldJson > 0) {
                self::assertSame($ldJson, substr_count($html, "constant('JSON_HEX_TAG'))|raw }}</script>"), $file->getPathname().': JSON-LD must be json_encode(... JSON_HEX_TAG)|raw');
            }
            $withoutLdJson = str_replace('<script type="application/ld+json">', '', $html);
            self::assertStringNotContainsString('<script', strtolower($withoutLdJson), $file->getPathname());
            self::assertStringNotContainsString('javascript:', strtolower($html), $file->getPathname());
            self::assertStringNotContainsString(' style=', $html, $file->getPathname());
        }
    }
}
