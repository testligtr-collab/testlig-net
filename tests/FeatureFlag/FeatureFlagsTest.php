<?php

declare(strict_types=1);

namespace App\Tests\FeatureFlag;

use App\FeatureFlag\FeatureFlag;
use App\FeatureFlag\FeatureFlags;
use App\Homepage\HeroSlide;
use App\PlatformSettings\PlatformSettingsProvider;
use App\PlatformSettings\PlatformSettingsSnapshot;
use App\Repository\PlatformSettingsRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Uid\Uuid;

final class FeatureFlagsTest extends TestCase
{
    public function testPublicModulesAreOnAndBotProtectionIsOffByDefault(): void
    {
        $defaults = PlatformSettingsSnapshot::defaults();

        foreach (FeatureFlag::cases() as $flag) {
            self::assertSame($flag->defaultEnabled(), $defaults->isFeatureEnabled($flag), $flag->value);
        }
        self::assertFalse($defaults->isFeatureEnabled(FeatureFlag::BotProtection));
        self::assertFalse($defaults->isFeatureEnabled(FeatureFlag::HighSchool));
        self::assertFalse($defaults->isFeatureEnabled(FeatureFlag::InteractiveCatalog));
        self::assertFalse($defaults->isFeatureEnabled(FeatureFlag::GuestExam));
        self::assertSame('Lise (9–12, TYT/AYT)', FeatureFlag::HighSchool->label());
        self::assertSame([], $defaults->featureFlags);
    }

    public function testTheAgreedFlagsIncludeBotProtectionOffByDefault(): void
    {
        self::assertSame(
            ['registration', 'teacher_application', 'institution_application', 'public_qna', 'news', 'bot_protection', 'high_school', 'interactive_catalog', 'guest_exam', 'code_exam', 'google_signup', 'microsoft_signup'],
            FeatureFlag::keys(),
        );
        foreach (FeatureFlag::cases() as $flag) {
            self::assertNotSame('', $flag->label());
            self::assertNotSame('', $flag->description());
            self::assertNotSame('', $flag->closedTitle());
        }
    }

    public function testStoredStatesAreRead(): void
    {
        $snapshot = PlatformSettingsSnapshot::fromRow($this->row('{"news":false,"registration":true}'));

        self::assertFalse($snapshot->isFeatureEnabled(FeatureFlag::News));
        self::assertTrue($snapshot->isFeatureEnabled(FeatureFlag::Registration));
        self::assertTrue($snapshot->isFeatureEnabled(FeatureFlag::PublicQna), 'missing key means ON');
        self::assertFalse($snapshot->isFeatureEnabled(FeatureFlag::BotProtection), 'missing key means OFF');
        self::assertFalse($snapshot->isFeatureEnabled(FeatureFlag::HighSchool), 'missing key means OFF');
        self::assertFalse($snapshot->isFeatureEnabled(FeatureFlag::InteractiveCatalog), 'missing key means OFF');

        $enabled = PlatformSettingsSnapshot::fromRow($this->row('{"high_school":true}'));
        self::assertTrue($enabled->isFeatureEnabled(FeatureFlag::HighSchool));
    }

    public function testCorruptJsonUsesEachFlagDefault(): void
    {
        foreach (['{not json', '"a string"', '123', '', 'null'] as $raw) {
            $snapshot = PlatformSettingsSnapshot::fromRow($this->row($raw));
            foreach (FeatureFlag::cases() as $flag) {
                self::assertSame($flag->defaultEnabled(), $snapshot->isFeatureEnabled($flag), $raw.' / '.$flag->value);
            }
        }
        $missingColumn = $this->row(null);
        unset($missingColumn['feature_flags']);
        self::assertTrue(PlatformSettingsSnapshot::fromRow($missingColumn)->isFeatureEnabled(FeatureFlag::News));
        self::assertFalse(PlatformSettingsSnapshot::fromRow($missingColumn)->isFeatureEnabled(FeatureFlag::BotProtection));
    }

    public function testUnknownKeysAndNonBooleanValuesAreIgnored(): void
    {
        $snapshot = PlatformSettingsSnapshot::fromRow($this->row('{"news":false,"made_up":false,"public_qna":0,"registration":"no"}'));

        self::assertSame(['news' => false], $snapshot->featureFlags);
        self::assertTrue($snapshot->isFeatureEnabled(FeatureFlag::PublicQna));
        self::assertTrue($snapshot->isFeatureEnabled(FeatureFlag::Registration));
    }

    public function testCacheRoundTripKeepsTheStatesAndAnOldCacheEntryMeansOn(): void
    {
        $snapshot = PlatformSettingsSnapshot::fromRow($this->row('{"news":false}'));
        $copy = PlatformSettingsSnapshot::fromCache($snapshot->toCache());

        self::assertFalse($copy->isFeatureEnabled(FeatureFlag::News));

        $legacy = $snapshot->toCache();
        unset($legacy['feature_flags']);
        self::assertTrue(PlatformSettingsSnapshot::fromCache($legacy)->isFeatureEnabled(FeatureFlag::News));
        self::assertFalse(PlatformSettingsSnapshot::fromCache($legacy)->isFeatureEnabled(FeatureFlag::BotProtection));
    }

    public function testInteractiveCatalogDefaultsOnInTestAndDevWhenTheKeyIsMissing(): void
    {
        $repository = $this->createMock(PlatformSettingsRepository::class);
        $repository->method('fetchRow')->willReturn($this->row(null));
        $provider = new PlatformSettingsProvider($repository, new TagAwareAdapter(new ArrayAdapter()), $this->createMock(LoggerInterface::class));

        self::assertTrue((new FeatureFlags($provider, 'test'))->isEnabled(FeatureFlag::InteractiveCatalog));
        self::assertTrue((new FeatureFlags($provider, 'dev'))->isEnabled(FeatureFlag::InteractiveCatalog));
        self::assertFalse((new FeatureFlags($provider, 'prod'))->isEnabled(FeatureFlag::InteractiveCatalog));
        self::assertFalse((new FeatureFlags($provider, 'test'))->isEnabled(FeatureFlag::HighSchool));
    }

    public function testDatabaseFailureKeepsPublicFlagsOnAndBotProtectionOff(): void
    {
        $repository = $this->createMock(PlatformSettingsRepository::class);
        $repository->method('fetchRow')->willThrowException(new \RuntimeException('database is down'));
        $provider = new PlatformSettingsProvider($repository, new TagAwareAdapter(new ArrayAdapter()), $this->createMock(LoggerInterface::class));
        $flags = new FeatureFlags($provider);

        foreach (FeatureFlag::cases() as $flag) {
            self::assertSame($flag->defaultEnabled(), $flags->isEnabled($flag), $flag->value);
        }
    }

    public function testServiceReadsTheSharedSnapshotAndInvalidateRefreshesIt(): void
    {
        $row = $this->row('{"news":false}');
        $repository = $this->createMock(PlatformSettingsRepository::class);
        $repository->expects(self::exactly(2))->method('fetchRow')->willReturnOnConsecutiveCalls($row, $this->row('{"news":true}'));
        $provider = new PlatformSettingsProvider($repository, new TagAwareAdapter(new ArrayAdapter()), $this->createMock(LoggerInterface::class));
        $flags = new FeatureFlags($provider);

        self::assertFalse($flags->isEnabled(FeatureFlag::News));
        self::assertFalse($flags->isEnabled(FeatureFlag::News), 'second read comes from the cache');
        $provider->invalidate();
        self::assertTrue($flags->isEnabled(FeatureFlag::News));
    }

    public function testRouteMappingCoversOnlyTheAgreedRoutes(): void
    {
        self::assertSame(FeatureFlag::Registration, FeatureFlag::forRoute('app_register'));
        self::assertSame(FeatureFlag::Registration, FeatureFlag::forRoute('app_register_flow'));
        self::assertSame(FeatureFlag::TeacherApplication, FeatureFlag::forRoute('app_teacher_application'));
        self::assertSame(FeatureFlag::InstitutionApplication, FeatureFlag::forRoute('app_institution_application'));
        self::assertSame(FeatureFlag::PublicQna, FeatureFlag::forRoute('app_public_qna_show'));
        self::assertSame(FeatureFlag::News, FeatureFlag::forRoute('app_blog_index'));

        foreach (['app_register_check_email', 'app_resend_verification', 'app_login', 'app_home', 'app_public_catalog', '', null] as $route) {
            self::assertNull(FeatureFlag::forRoute($route), (string) $route);
        }
    }

    public function testLinkFilteringDropsOnlyClosedModules(): void
    {
        $repository = $this->createMock(PlatformSettingsRepository::class);
        $repository->method('fetchRow')->willReturn($this->row('{"news":false}'));
        $flags = new FeatureFlags(new PlatformSettingsProvider($repository, new TagAwareAdapter(new ArrayAdapter()), $this->createMock(LoggerInterface::class)));

        $links = [
            ['key' => 'home', 'route' => 'app_home'],
            ['key' => 'news', 'route' => 'app_news_index'],
            ['key' => 'page', 'route' => null],
            ['key' => 'register', 'route' => 'app_register'],
        ];

        self::assertSame(['home', 'page', 'register'], array_column($flags->filterLinks($links), 'key'));
    }

    public function testHeroSlideKeepsItsContentWhenOnlyTheButtonIsDropped(): void
    {
        $slide = new HeroSlide('Başlık', 'Giriş', 'hero-world', '/images/x.png', 'Alt', 530, 312, 'news', 'Haberleri Gör', '/haberler', 'Özel etiket');
        $plain = $slide->withoutButton();

        self::assertNull($plain->buttonHref);
        self::assertNull($plain->buttonTargetKey);
        self::assertNull($plain->buttonLabel);
        self::assertSame('Başlık', $plain->title);
        self::assertSame('/images/x.png', $plain->imagePath);
        self::assertSame('/haberler', $slide->buttonHref, 'the original slide is immutable');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(?string $featureFlags): array
    {
        return [
            'id' => Uuid::v7()->toBinary(),
            'maintenance_enabled' => 0,
            'maintenance_message' => '',
            'banner_enabled' => 0,
            'banner_text' => '',
            'banner_tone' => 'info',
            'banner_link_page_id' => null,
            'banner_starts_at' => null,
            'banner_ends_at' => null,
            'feature_flags' => $featureFlags,
            'version' => 3,
            'updated_at' => '2026-06-01 12:00:00',
        ];
    }
}
