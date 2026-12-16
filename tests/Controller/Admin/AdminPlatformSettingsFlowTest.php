<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Enum\UserRole;
use App\Tests\Support\PlatformSettingsTestSupport;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class AdminPlatformSettingsFlowTest extends WebTestCase
{
    use PlatformSettingsTestSupport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanupPlatformSettings();
    }

    protected function tearDown(): void
    {
        $this->cleanupPlatformSettings();
        parent::tearDown();
    }

    public function testOnlyActiveVerifiedSuperAdminReachesTheScreen(): void
    {
        $admin = $this->createUser('platform_admin@example.com', UserRole::Admin);
        $moderator = $this->createUser('platform_mod@example.com', UserRole::Moderator);
        $teacher = $this->createUser('platform_teacher@example.com', UserRole::Teacher);
        $student = $this->createUser('platform_student@example.com', UserRole::Student);
        $unverifiedSa = $this->createUser('platform_unverified_sa@example.com', UserRole::SuperAdmin, verified: false);

        foreach ([$admin, $moderator, $teacher, $student, $unverifiedSa] as $account) {
            $client = $this->loggedInClient($account);
            $client->request('GET', '/yonetim/bolum/ayarlar');
            self::assertResponseStatusCodeSame(403, $account->getEmail());
            $client->request('POST', '/yonetim/bolum/ayarlar', ['_token' => 'invalid', 'expected_version' => '0', 'maintenance_enabled' => '1', 'maintenance_confirm' => '1']);
            self::assertResponseStatusCodeSame(403, $account->getEmail());
            $client->request('POST', '/yonetim/bolum/ayarlar/sifirla', ['_token' => 'invalid', 'expected_version' => '0']);
            self::assertResponseStatusCodeSame(403, $account->getEmail());
        }
        self::assertSame(0, $this->rowCount());

        $anon = $this->browser();
        $anon->request('GET', '/yonetim/bolum/ayarlar');
        self::assertResponseRedirects('/giris');
        $anon->request('POST', '/yonetim/bolum/ayarlar');
        self::assertResponseRedirects('/giris');
        self::assertSame(0, $this->rowCount());

        $adminClient = $this->loggedInClient($admin);
        $adminClient->request('GET', '/yonetim');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#panel-sidebar a[href="/yonetim/bolum/ayarlar"]');
    }

    public function testSuperAdminSavesBannerMaintenanceAndResets(): void
    {
        $sa = $this->createUser('platform_sa@example.com', UserRole::SuperAdmin);
        $client = $this->loggedInClient($sa);

        $client->request('GET', '/yonetim');
        self::assertSelectorExists('#panel-sidebar a[href="/yonetim/bolum/ayarlar"]');
        self::assertSelectorTextContains('#panel-sidebar a[href="/yonetim/bolum/ayarlar"]', 'Platform ayarları');

        $client->request('GET', '/yonetim/yol-haritasi');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.admin-roadmap-card:contains("Platform ayarları")');

        $client->request('GET', '/yonetim/bolum/ayarlar');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('h1', 'Platform ayarları');
        self::assertSelectorTextSame('[data-testid="platform-settings-version"]', '0');
        self::assertSelectorExists('[data-testid="platform-banner-preview"]');
        self::assertSelectorNotExists('[data-testid="platform-settings-reset"]');

        // Banner only; maintenance stays off and needs no confirmation.
        $this->submit($client, [
            'banner_enabled' => '1',
            'banner_text' => 'Hafta sonu planlı yenileme var.',
            'banner_tone' => 'warning',
            'banner_starts_at' => '2026-01-01T09:00',
            'banner_ends_at' => '2036-01-01T09:00',
        ]);
        self::assertResponseRedirects('/yonetim/bolum/ayarlar');
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'Platform ayarları kaydedildi.');
        self::assertSelectorTextSame('[data-testid="platform-settings-version"]', '1');
        self::assertSame(1, $this->rowCount());

        $row = $this->row();
        self::assertSame('warning', $row['banner_tone']);
        self::assertSame(1, (int) $row['banner_enabled']);
        self::assertSame(0, (int) $row['maintenance_enabled']);
        // Istanbul (UTC+3) local 09:00 is stored as 06:00 UTC.
        self::assertSame('2026-01-01 06:00:00', $row['banner_starts_at']);
        self::assertSame('2036-01-01 06:00:00', $row['banner_ends_at']);
        $client->request('GET', '/yonetim/bolum/ayarlar');
        self::assertSelectorExists('input[name="banner_starts_at"][value="2026-01-01T09:00"]');

        // Opening maintenance without the confirmation checkbox is rejected and writes nothing.
        $this->submit($client, [
            'banner_enabled' => '1',
            'banner_text' => 'Hafta sonu planlı yenileme var.',
            'banner_tone' => 'warning',
            'maintenance_enabled' => '1',
            'maintenance_message' => 'Veritabanı bakımı yapılıyor.',
        ], 1);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-testid="platform-settings-error"]', 'onay kutusunu');
        self::assertSame(0, (int) $this->row()['maintenance_enabled']);
        self::assertSame(1, (int) $this->row()['version']);

        // With the confirmation it opens, bumps the version and audits names only.
        $this->submit($client, [
            'banner_enabled' => '1',
            'banner_text' => 'Hafta sonu planlı yenileme var.',
            'banner_tone' => 'warning',
            'banner_starts_at' => '2026-01-01T09:00',
            'banner_ends_at' => '2036-01-01T09:00',
            'maintenance_enabled' => '1',
            'maintenance_confirm' => '1',
            'maintenance_message' => 'Veritabanı bakımı yapılıyor.',
        ], 1);
        self::assertResponseRedirects('/yonetim/bolum/ayarlar');
        self::assertSame(1, (int) $this->row()['maintenance_enabled']);
        self::assertSame(2, (int) $this->row()['version']);

        // Unchanged re-save keeps the version (no write, no audit).
        $this->submit($client, [
            'banner_enabled' => '1',
            'banner_text' => 'Hafta sonu planlı yenileme var.',
            'banner_tone' => 'warning',
            'banner_starts_at' => '2026-01-01T09:00',
            'banner_ends_at' => '2036-01-01T09:00',
            'maintenance_enabled' => '1',
            'maintenance_message' => 'Veritabanı bakımı yapılıyor.',
        ], 2);
        self::assertResponseRedirects('/yonetim/bolum/ayarlar');
        self::assertSame(2, (int) $this->row()['version']);

        $audits = $this->auditMetadata();
        self::assertCount(2, $audits);
        foreach ($audits as $metadata) {
            self::assertStringNotContainsString('Hafta sonu', $metadata);
            self::assertStringNotContainsString('Veritabanı', $metadata);
            $decoded = json_decode($metadata, true, 512, \JSON_THROW_ON_ERROR);
            self::assertSame('platform_settings', $decoded['resource_type'] ?? null);
            self::assertIsArray($decoded['changed_fields'] ?? null);
            self::assertIsBool($decoded['maintenance_enabled'] ?? null);
        }
        $decodedAudits = array_map(static fn (string $m): array => json_decode($m, true, 512, \JSON_THROW_ON_ERROR), $audits);
        $withMaintenance = array_values(array_filter($decodedAudits, static fn (array $d): bool => true === $d['maintenance_enabled']));
        self::assertCount(1, $withMaintenance);
        $last = $withMaintenance[0];
        self::assertContains('maintenance_enabled', $last['changed_fields']);
        self::assertContains('maintenance_message', $last['changed_fields']);
        self::assertNotContains('banner_text', $last['changed_fields']);

        // Reset deletes the row, so maintenance is off again.
        $crawler = $client->request('GET', '/yonetim/bolum/ayarlar');
        self::assertSelectorExists('[data-testid="platform-settings-reset"]');
        $resetForm = $crawler->filter('form[action="/yonetim/bolum/ayarlar/sifirla"]')->form();
        $client->submit($resetForm);
        self::assertResponseRedirects('/yonetim/bolum/ayarlar');
        self::assertSame(0, $this->rowCount());
        self::assertCount(3, $this->auditMetadata());
    }

    public function testValidationConflictAndCsrf(): void
    {
        $sa = $this->createUser('platform_sa_validation@example.com', UserRole::SuperAdmin);
        $client = $this->loggedInClient($sa);

        $cases = [
            'html in banner' => ['banner_enabled' => '1', 'banner_text' => '<b>Duyuru</b>', 'banner_tone' => 'info'],
            'banner text too long' => ['banner_enabled' => '1', 'banner_text' => str_repeat('a', 161), 'banner_tone' => 'info'],
            'enabled banner without text' => ['banner_enabled' => '1', 'banner_text' => '', 'banner_tone' => 'info'],
            'unknown tone' => ['banner_text' => 'Metin', 'banner_tone' => 'danger'],
            'end not after start' => ['banner_text' => 'Metin', 'banner_tone' => 'info', 'banner_starts_at' => '2026-05-01T10:00', 'banner_ends_at' => '2026-05-01T10:00'],
            'bad datetime' => ['banner_text' => 'Metin', 'banner_tone' => 'info', 'banner_starts_at' => '2026-13-45T99:99'],
            'maintenance message too long' => ['maintenance_message' => str_repeat('b', 301), 'banner_tone' => 'info'],
            'external link' => ['banner_text' => 'Metin', 'banner_tone' => 'info', 'banner_link_page_id' => 'https://example.com/'],
        ];
        foreach ($cases as $label => $fields) {
            $this->submit($client, $fields);
            self::assertResponseStatusCodeSame(422, $label);
            self::assertSelectorExists('[data-testid="platform-settings-error"]');
        }
        self::assertSame(0, $this->rowCount());

        // A draft/unpublished page cannot be the link target.
        $draft = $this->createSitePage($sa, 'ps-taslak', false);
        $client = $this->loggedInClient($sa);
        $this->submit($client, ['banner_text' => 'Metin', 'banner_tone' => 'info', 'banner_link_page_id' => $draft->getId()->toRfc4122()]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-testid="platform-settings-error"]', 'yayında olmadığı');
        self::assertSame(0, $this->rowCount());

        // Stale version: a second form opened earlier loses with 409 and writes nothing.
        $this->submit($client, ['banner_text' => 'İlk kayıt', 'banner_tone' => 'success']);
        self::assertResponseRedirects('/yonetim/bolum/ayarlar');
        self::assertSame(1, (int) $this->row()['version']);
        $this->submit($client, ['banner_text' => 'Eski form', 'banner_tone' => 'info'], 0);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('İlk kayıt', $this->row()['banner_text']);

        // Missing/invalid CSRF and missing version.
        $client->request('POST', '/yonetim/bolum/ayarlar', ['_token' => 'invalid', 'expected_version' => '1', 'banner_text' => 'x']);
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/yonetim/bolum/ayarlar', ['banner_text' => 'x']);
        self::assertResponseStatusCodeSame(403);
        $token = $client->request('GET', '/yonetim/bolum/ayarlar')->filter('input[name="_token"]')->first()->attr('value');
        $client->request('POST', '/yonetim/bolum/ayarlar', ['_token' => $token, 'banner_text' => 'x']);
        self::assertResponseStatusCodeSame(422);
        $client->request('POST', '/yonetim/bolum/ayarlar/sifirla', ['_token' => 'invalid', 'expected_version' => '1']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('İlk kayıt', $this->row()['banner_text']);
    }

    /**
     * @param array<string, string> $fields
     */
    private function submit(KernelBrowser $client, array $fields, int $version = 0): void
    {
        $crawler = $client->request('GET', '/yonetim/bolum/ayarlar');
        $token = $crawler->filter('input[name="_token"]')->first()->attr('value');
        $client->request('POST', '/yonetim/bolum/ayarlar', ['_token' => $token, 'expected_version' => (string) $version] + $fields);
    }

    private function rowCount(): int
    {
        return (int) $this->platformConnection()->fetchOne('SELECT COUNT(*) FROM platform_settings');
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
