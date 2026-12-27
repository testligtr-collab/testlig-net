<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Enum\UserRole;
use App\FeatureFlag\FeatureFlag;
use App\Tests\Support\PlatformSettingsTestSupport;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class AdminFeatureFlagSettingsTest extends WebTestCase
{
    use PlatformSettingsTestSupport;

    private const EMAIL_LIKE = 'ffadmin_%@example.com';
    private const PATH = '/yonetim/bolum/ayarlar';

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanupPlatformSettings(self::EMAIL_LIKE);
    }

    protected function tearDown(): void
    {
        $this->cleanupPlatformSettings(self::EMAIL_LIKE);
        parent::tearDown();
    }

    public function testFeatureCardListsEveryFlagCheckedByDefault(): void
    {
        $client = $this->loggedInClient($this->createUser('ffadmin_sa_view@example.com', UserRole::SuperAdmin));
        $client->request('GET', self::PATH);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="platform-features-card"]');
        self::assertSelectorTextContains('#features-heading', 'Özellikler');
        foreach (FeatureFlag::cases() as $flag) {
            if ($flag->defaultEnabled()) {
                self::assertSelectorExists(\sprintf('[data-testid="platform-feature-%s"][checked]', $flag->value), $flag->value);
            } else {
                self::assertSelectorNotExists(\sprintf('[data-testid="platform-feature-%s"][checked]', $flag->value), $flag->value);
            }
            self::assertSelectorTextContains('[data-testid="platform-features-card"]', $flag->label());
        }
    }

    public function testSuperAdminClosesAndReopensAFlagWithAuditAndWithoutTouchingOtherSettings(): void
    {
        $sa = $this->createUser('ffadmin_sa_save@example.com', UserRole::SuperAdmin);
        $client = $this->loggedInClient($sa);

        // Close "news": every other switch stays checked.
        $this->submit($client, ['features' => ['registration', 'teacher_application', 'institution_application', 'public_qna']]);
        self::assertResponseRedirects(self::PATH);
        self::assertSame(
            ['registration' => true, 'teacher_application' => true, 'institution_application' => true, 'public_qna' => true, 'news' => false, 'bot_protection' => false, 'high_school' => false, 'interactive_catalog' => false, 'guest_exam' => false, 'code_exam' => false, 'google_signup' => false, 'microsoft_signup' => false],
            $this->storedFlags(),
        );
        self::assertSame(1, (int) $this->row()['version']);

        $client->request('GET', self::PATH);
        self::assertSelectorNotExists('[data-testid="platform-feature-news"][checked]');
        self::assertSelectorExists('[data-testid="platform-feature-registration"][checked]');

        // The change is live at once: the public page is gone.
        $visitor = $this->browser();
        $visitor->request('GET', '/haberler');
        self::assertResponseStatusCodeSame(404);

        // A submission without the feature section never changes the stored states.
        // (A new browser client replaces the previous one, so sign in again after the visitor request.)
        $client = $this->loggedInClient($sa);
        $this->submit($client, ['banner_enabled' => '1', 'banner_text' => 'Duyuru', 'banner_tone' => 'info'], 1, withFeatures: false);
        self::assertResponseRedirects(self::PATH);
        self::assertFalse($this->storedFlags()['news']);
        self::assertSame(2, (int) $this->row()['version']);

        // Re-open it.
        $client = $this->loggedInClient($sa);
        $this->submit($client, ['banner_enabled' => '1', 'banner_text' => 'Duyuru', 'banner_tone' => 'info', 'features' => $this->publicFlags()], 2);
        self::assertResponseRedirects(self::PATH);
        self::assertTrue($this->storedFlags()['news']);
        $visitor = $this->browser();
        $visitor->request('GET', '/haberler');
        self::assertResponseStatusCodeSame(200);

        // An unchanged re-save does not bump the version.
        $client = $this->loggedInClient($sa);
        $this->submit($client, ['banner_enabled' => '1', 'banner_text' => 'Duyuru', 'banner_tone' => 'info', 'features' => $this->publicFlags()], 3);
        self::assertSame(3, (int) $this->row()['version']);

        $audits = array_map(static fn (string $m): array => json_decode($m, true, 512, \JSON_THROW_ON_ERROR), $this->auditMetadata());
        self::assertCount(3, $audits);
        self::assertSame(['news'], $audits[0]['feature_flags_disabled']);
        self::assertSame([], $audits[0]['feature_flags_enabled']);
        self::assertContains('feature_flags', $audits[0]['changed_fields']);
        self::assertSame([], $audits[1]['feature_flags_disabled']);
        self::assertNotContains('feature_flags', $audits[1]['changed_fields']);
        self::assertSame(['news'], $audits[2]['feature_flags_enabled']);
        self::assertSame([], $audits[2]['feature_flags_disabled']);
    }

    public function testUnknownKeysAreDroppedAndUnlistedFlagsCloseOnTheFirstSave(): void
    {
        $client = $this->loggedInClient($this->createUser('ffadmin_sa_unknown@example.com', UserRole::SuperAdmin));
        $this->submit($client, ['features' => ['registration', 'made_up_flag', 'news']]);

        self::assertResponseRedirects(self::PATH);
        $stored = $this->storedFlags();
        self::assertSame(FeatureFlag::keys(), array_keys($stored));
        self::assertSame(['registration' => true, 'teacher_application' => false, 'institution_application' => false, 'public_qna' => false, 'news' => true, 'bot_protection' => false, 'high_school' => false, 'interactive_catalog' => false, 'guest_exam' => false, 'code_exam' => false, 'google_signup' => false, 'microsoft_signup' => false], $stored);
        self::assertStringNotContainsString('made_up_flag', (string) $this->row()['feature_flags']);
    }

    public function testResetOpensEveryFlagAgain(): void
    {
        $sa = $this->createUser('ffadmin_sa_reset@example.com', UserRole::SuperAdmin);
        $client = $this->loggedInClient($sa);
        $this->submit($client, ['features' => []]);
        self::assertResponseRedirects(self::PATH);
        self::assertSame(array_fill_keys(FeatureFlag::keys(), false), $this->storedFlags());

        $visitor = $this->browser();
        $visitor->request('GET', '/kayit');
        self::assertSelectorExists('[data-feature-disabled]');

        $client = $this->loggedInClient($sa);
        $crawler = $client->request('GET', self::PATH);
        $client->submit($crawler->filter('form[action="/yonetim/bolum/ayarlar/sifirla"]')->form());
        self::assertResponseRedirects(self::PATH);
        self::assertSame(0, (int) $this->platformConnection()->fetchOne('SELECT COUNT(*) FROM platform_settings'));

        $visitor = $this->browser();
        $visitor->request('GET', '/kayit');
        self::assertSelectorNotExists('[data-feature-disabled]');
        $visitor->request('GET', '/haberler');
        self::assertResponseStatusCodeSame(200);

        $audits = array_map(static fn (string $m): array => json_decode($m, true, 512, \JSON_THROW_ON_ERROR), $this->auditMetadata());
        $last = end($audits);
        self::assertIsArray($last);
        self::assertTrue($last['reset_to_default']);
        self::assertSame($this->publicFlags(), $last['feature_flags_enabled']);
    }

    public function testStaleVersionIsRejectedWithConflictAndWritesNothing(): void
    {
        $client = $this->loggedInClient($this->createUser('ffadmin_sa_conflict@example.com', UserRole::SuperAdmin));
        $this->submit($client, ['features' => $this->publicFlags()]);
        self::assertSame(1, (int) $this->row()['version']);

        $this->submit($client, ['features' => []], 0);
        self::assertResponseStatusCodeSame(409);
        $expected = array_fill_keys($this->publicFlags(), true);
        $expected['bot_protection'] = false;
        $expected['high_school'] = false;
        $expected['interactive_catalog'] = false;
        $expected['guest_exam'] = false;
        $expected['code_exam'] = false;
        $expected['google_signup'] = false;
        $expected['microsoft_signup'] = false;
        self::assertSame($expected, $this->storedFlags());
        self::assertSame(1, (int) $this->row()['version']);
    }

    public function testNoOneButASuperAdminCanSaveFlagsAndCsrfIsRequired(): void
    {
        $others = [
            $this->createUser('ffadmin_admin@example.com', UserRole::Admin),
            $this->createUser('ffadmin_mod@example.com', UserRole::Moderator),
            $this->createUser('ffadmin_teacher@example.com', UserRole::Teacher),
        ];
        foreach ($others as $account) {
            $client = $this->loggedInClient($account);
            $client->request('POST', self::PATH, ['_token' => 'invalid', 'expected_version' => '0', 'features_submitted' => '1']);
            self::assertResponseStatusCodeSame(403, $account->getEmail());
        }

        $anon = $this->browser();
        $anon->request('POST', self::PATH, ['features_submitted' => '1']);
        self::assertResponseRedirects('/giris');

        $sa = $this->loggedInClient($this->createUser('ffadmin_sa_csrf@example.com', UserRole::SuperAdmin));
        $sa->request('POST', self::PATH, ['_token' => 'invalid', 'expected_version' => '0', 'features_submitted' => '1']);
        self::assertResponseStatusCodeSame(403);
        $sa->request('POST', self::PATH, ['expected_version' => '0', 'features_submitted' => '1']);
        self::assertResponseStatusCodeSame(403);

        self::assertSame(0, (int) $this->platformConnection()->fetchOne('SELECT COUNT(*) FROM platform_settings'));
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function submit(KernelBrowser $client, array $fields, int $version = 0, bool $withFeatures = true): void
    {
        $crawler = $client->request('GET', self::PATH);
        $token = $crawler->filter('input[name="_token"]')->first()->attr('value');
        $payload = ['_token' => $token, 'expected_version' => (string) $version] + $fields;
        if ($withFeatures) {
            $payload['features_submitted'] = '1';
        }
        $client->request('POST', self::PATH, $payload);
    }

    /**
     * @return list<string>
     */
    private function publicFlags(): array
    {
        return array_values(array_filter(
            FeatureFlag::keys(),
            static fn (string $key): bool => !\in_array($key, ['bot_protection', 'high_school', 'interactive_catalog', 'guest_exam', 'code_exam', 'google_signup', 'microsoft_signup'], true),
        ));
    }

    /**
     * @return array<string, bool>
     */
    private function storedFlags(): array
    {
        $raw = $this->row()['feature_flags'];
        self::assertIsString($raw);
        $decoded = json_decode($raw, true, 8, \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(): array
    {
        $row = $this->platformConnection()->fetchAssociative('SELECT * FROM platform_settings LIMIT 1');
        self::assertIsArray($row);

        return $row;
    }

    /**
     * @return list<string>
     */
    private function auditMetadata(): array
    {
        /** @var list<string> $rows */
        $rows = $this->platformConnection()->fetchFirstColumn("SELECT metadata FROM security_audit_events WHERE action = 'platform_settings_updated' ORDER BY occurred_at ASC, id ASC");

        return $rows;
    }
}
