<?php

declare(strict_types=1);

namespace App\Tests\UiPreview;

use PHPUnit\Framework\TestCase;

/**
 * Homepage cards follow the solid, full-colour reference design: a grade without content is told by
 * text (aria-label, "Yakında", panel copy), never by a hatch pattern or faded artwork.
 */
final class HomepageSolidCardsStyleTest extends TestCase
{
    private string $css;

    protected function setUp(): void
    {
        $css = file_get_contents(\dirname(__DIR__, 2).'/assets/styles/app.css');
        self::assertIsString($css);
        $this->css = $css;
    }

    public function testNoGradeBookUsesAHatchPattern(): void
    {
        self::assertStringNotContainsString('hp-book--soon', $this->css);
        self::assertStringNotContainsString('repeating-linear-gradient', $this->homepageRules());
    }

    public function testSoonCardArtworkIsNotFaded(): void
    {
        self::assertStringNotContainsString('hp-vcard--soon .hp-vcard__art', $this->css);
        self::assertDoesNotMatchRegularExpression('/\.hp-vcard[^{]*__art[^{]*\{[^}]*opacity\s*:/', $this->css);
    }

    public function testSoonBadgeUsesTheCardAccentInsteadOfGrey(): void
    {
        self::assertMatchesRegularExpression(
            '/\.hp-vcard__soon-badge\s*\{[^}]*background:\s*color-mix\(in srgb, var\(--hp-accent\)[^}]*color:\s*var\(--hp-accent\)/s',
            $this->css,
        );
        self::assertStringNotContainsString('#e8ecf2', $this->css);
    }

    public function testGradePanelFollowsTheReferenceBreakpoints(): void
    {
        self::assertStringContainsString('@media (max-width: 1050px)', $this->css);
        self::assertStringContainsString('@media (max-width: 540px)', $this->css);
        self::assertMatchesRegularExpression('/\.hp-grade-stats\s*\{[^}]*grid-template-columns:\s*repeat\(4,/s', $this->css);
        self::assertStringContainsString('background: #eaf7ff', $this->css);
    }

    private function homepageRules(): string
    {
        preg_match_all('/\.homepage-v2[^{]*\{[^}]*\}/s', $this->css, $matches);

        return implode("\n", $matches[0]);
    }
}
