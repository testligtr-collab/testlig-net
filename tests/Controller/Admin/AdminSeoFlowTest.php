<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Entity\User;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\UserRepository;
use App\Service\Homepage\HomepageSeoResolver;
use App\Service\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

final class AdminSeoFlowTest extends WebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanup();
    }

    protected function tearDown(): void
    {
        $this->cleanup();
        parent::tearDown();
    }

    public function testEndToEndFlowAuthorizationValidationConcurrencyAndReset(): void
    {
        $saOne = $this->createUser('seo_sa1@example.com', UserRole::SuperAdmin);
        $saTwo = $this->createUser('seo_sa2@example.com', UserRole::SuperAdmin);
        $admin = $this->createUser('seo_admin@example.com', UserRole::Admin);
        $moderator = $this->createUser('seo_mod@example.com', UserRole::Moderator);
        $teacher = $this->createUser('seo_teacher@example.com', UserRole::Teacher);
        $student = $this->createUser('seo_student@example.com', UserRole::Student);
        $unverifiedSa = $this->createUser('seo_unverified_sa@example.com', UserRole::SuperAdmin, verified: false);

        // Step 1: Without any DB record, the anonymous homepage keeps today's metadata.
        $anon = $this->browser();
        $anon->request('GET', '/');
        self::assertResponseIsSuccessful();
        $this->assertHomepageSeo($anon, HomepageSeoResolver::DEFAULT_TITLE, HomepageSeoResolver::DEFAULT_DESCRIPTION, HomepageSeoResolver::DEFAULT_TITLE, HomepageSeoResolver::DEFAULT_DESCRIPTION, 'hero-world-clean');
        self::assertSelectorTextContains('section.hp-hero h1', 'Öğrenmek için');
        $catalogOgTitle = $this->catalogOgTitle($anon);
        $this->assertSeoRowCount(0);

        // Unauthorized roles (real login) receive 403 on GET and both POSTs.
        foreach ([
            [$admin, true],
            [$moderator, false],
            [$teacher, false],
            [$student, false],
        ] as [$account, $hasAdminShell]) {
            $client = $this->browser();
            $this->submitLogin($client, $account->getEmail());
            if ($hasAdminShell) {
                $client->request('GET', '/yonetim');
                self::assertResponseIsSuccessful();
                self::assertSelectorNotExists('a[href="/yonetim/bolum/seo"]');
            }
            $client->request('GET', '/yonetim/bolum/seo');
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', '/yonetim/bolum/seo', [
                '_token' => 'invalid',
                'expected_version' => '0',
                'seo_title' => 'Yetkisiz deneme',
            ]);
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', '/yonetim/bolum/seo/sifirla', [
                '_token' => 'invalid',
                'expected_version' => '0',
            ]);
            self::assertResponseStatusCodeSame(403);
        }
        $this->assertSeoRowCount(0);

        // Unverified SuperAdmin cannot use the form login and is rejected even with a session.
        $unverifiedLoginClient = $this->browser();
        $this->submitLogin($unverifiedLoginClient, $unverifiedSa->getEmail());
        $unverifiedLoginClient->request('GET', '/yonetim/bolum/seo');
        self::assertResponseRedirects('/giris');

        $unverifiedSessionClient = $this->browser();
        $unverifiedSessionClient->loginUser($unverifiedSa);
        $unverifiedSessionClient->request('GET', '/yonetim/bolum/seo');
        self::assertResponseStatusCodeSame(403);
        $unverifiedSessionClient->request('POST', '/yonetim/bolum/seo', [
            '_token' => 'invalid',
            'expected_version' => '0',
            'seo_title' => 'Yetkisiz deneme',
        ]);
        self::assertResponseStatusCodeSame(403);

        // Anonymous is redirected to login for every management route.
        self::getClient($anon);
        $anon->request('GET', '/yonetim/bolum/seo');
        self::assertResponseRedirects('/giris');
        $anon->request('POST', '/yonetim/bolum/seo', ['seo_title' => 'Anonim deneme']);
        self::assertResponseRedirects('/giris');
        $anon->request('POST', '/yonetim/bolum/seo/sifirla');
        self::assertResponseRedirects('/giris');
        $this->assertSeoRowCount(0);

        // Step 2: SuperAdmin opens the screen; GET is read-only and shows the default state.
        $saOneClient = $this->browser();
        $this->submitLogin($saOneClient, $saOne->getEmail());
        $saOneClient->request('GET', '/yonetim');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#panel-sidebar a[href="/yonetim/bolum/seo"]');

        $saOneCrawler = $saOneClient->request('GET', '/yonetim/bolum/seo');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('[data-testid="seo-settings-state"]', 'Kod varsayılanı etkin');
        self::assertSelectorTextSame('[data-testid="seo-version"]', '0');
        self::assertSame('', (string) $saOneCrawler->filter('[data-testid="seo-title"]')->attr('value'));
        self::assertSelectorTextSame('[data-testid="preview-search-title"]', HomepageSeoResolver::DEFAULT_TITLE);
        $this->assertSeoRowCount(0);

        // Missing or invalid CSRF is rejected before any write.
        $saOneClient->request('POST', '/yonetim/bolum/seo', [
            'expected_version' => '0',
            'seo_title' => 'CSRF denemesi',
        ]);
        self::assertResponseStatusCodeSame(403);
        [$saveToken] = $this->seoFormState($saOneClient);
        $saOneClient->request('POST', '/yonetim/bolum/seo', [
            '_token' => 'invalid-token',
            'expected_version' => '0',
            'seo_title' => 'CSRF denemesi',
        ]);
        self::assertResponseStatusCodeSame(403);
        $this->assertSeoRowCount(0);

        // First-save race: both SuperAdmins saw version 0; the second save must lose with 409.
        $saTwoClient = $this->browser();
        $this->submitLogin($saTwoClient, $saTwo->getEmail());
        $saTwoClient->request('GET', '/yonetim/bolum/seo');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-testid="seo-version"]', '0');

        self::getClient($saOneClient);
        [$saveToken] = $this->seoFormState($saOneClient);
        $saOneClient->request('POST', '/yonetim/bolum/seo', [
            '_token' => $saveToken,
            'expected_version' => '0',
            'seo_title' => 'Özel arama başlığı',
            'seo_description' => 'Özel meta açıklaması',
            'seo_social_title' => '',
            'seo_social_description' => '',
            'seo_social_image' => 'hero-students',
        ]);
        self::assertResponseStatusCodeSame(303);
        $this->assertSeoRowCount(1);

        self::getClient($saTwoClient);
        [$saTwoToken] = $this->seoFormState($saTwoClient);
        $saTwoClient->request('POST', '/yonetim/bolum/seo', [
            '_token' => $saTwoToken,
            'expected_version' => '0',
            'seo_title' => 'Yarışı kaybeden başlık',
            'seo_description' => '',
            'seo_social_title' => '',
            'seo_social_description' => '',
            'seo_social_image' => 'hero-world-clean',
        ]);
        self::assertResponseStatusCodeSame(409);

        // Step 3: The anonymous homepage now resolves the custom record; social fields
        // fall back to the search fields, the Hero H1 and the catalog metadata stay untouched.
        self::getClient($anon);
        $anon->request('GET', '/');
        self::assertResponseIsSuccessful();
        $this->assertHomepageSeo($anon, 'Özel arama başlığı', 'Özel meta açıklaması', 'Özel arama başlığı', 'Özel meta açıklaması', 'hero-students');
        self::assertSelectorTextContains('section.hp-hero h1', 'Öğrenmek için');
        self::assertSame($catalogOgTitle, $this->catalogOgTitle($anon));

        // A no-op save keeps the version; invalid forms never write partially.
        self::getClient($saOneClient);
        [$saveToken, $formVersion] = $this->seoFormState($saOneClient);
        self::assertSame('1', $formVersion);
        $saOneClient->request('POST', '/yonetim/bolum/seo', [
            '_token' => $saveToken,
            'expected_version' => '1',
            'seo_title' => 'Özel arama başlığı',
            'seo_description' => 'Özel meta açıklaması',
            'seo_social_title' => '',
            'seo_social_description' => '',
            'seo_social_image' => 'hero-students',
        ]);
        self::assertResponseStatusCodeSame(303);
        [, $formVersion] = $this->seoFormState($saOneClient);
        self::assertSame('1', $formVersion);
        $this->assertAuditCount(1);

        foreach ([
            'unknown image' => ['seo_social_image' => 'olmayan-gorsel'],
            'long title' => ['seo_title' => str_repeat('a', HomepageSeoResolver::TITLE_MAX_LENGTH + 1)],
            'long description' => ['seo_description' => str_repeat('a', HomepageSeoResolver::DESCRIPTION_MAX_LENGTH + 1)],
            'long social title' => ['seo_social_title' => str_repeat('a', HomepageSeoResolver::SOCIAL_TITLE_MAX_LENGTH + 1)],
            'long social description' => ['seo_social_description' => str_repeat('a', HomepageSeoResolver::SOCIAL_DESCRIPTION_MAX_LENGTH + 1)],
            'html title' => ['seo_title' => '<b>Kalın</b> başlık'],
            'html description' => ['seo_description' => 'Açıklama <script>alert(1)</script>'],
        ] as $case => $overrides) {
            [$token] = $this->seoFormState($saOneClient);
            $saOneClient->request('POST', '/yonetim/bolum/seo', array_merge([
                '_token' => $token,
                'expected_version' => '1',
                'seo_title' => 'Özel arama başlığı',
                'seo_description' => 'Özel meta açıklaması',
                'seo_social_title' => '',
                'seo_social_description' => '',
                'seo_social_image' => 'hero-students',
            ], $overrides));
            self::assertResponseStatusCodeSame(422, $case);
        }

        [$token] = $this->seoFormState($saOneClient);
        $saOneClient->request('POST', '/yonetim/bolum/seo', [
            '_token' => $token,
            'seo_title' => 'Sürümsüz kayıt',
            'seo_social_image' => 'hero-world-clean',
        ]);
        self::assertResponseStatusCodeSame(422);

        self::getClient($anon);
        $anon->request('GET', '/');
        $this->assertHomepageSeo($anon, 'Özel arama başlığı', 'Özel meta açıklaması', 'Özel arama başlığı', 'Özel meta açıklaması', 'hero-students');
        $this->assertAuditCount(1);

        // Step 4: A partial save (only the social title) falls back everywhere else,
        // and attribute escaping in the head stays correct for quotes and ampersands.
        self::getClient($saOneClient);
        [$saveToken] = $this->seoFormState($saOneClient);
        $saOneClient->request('POST', '/yonetim/bolum/seo', [
            '_token' => $saveToken,
            'expected_version' => '1',
            'seo_title' => '',
            'seo_description' => '',
            'seo_social_title' => 'Paylaşım başlığı',
            'seo_social_description' => '',
            'seo_social_image' => 'hero-world-clean',
        ]);
        self::assertResponseStatusCodeSame(303);

        self::getClient($anon);
        $anon->request('GET', '/');
        $this->assertHomepageSeo($anon, HomepageSeoResolver::DEFAULT_TITLE, HomepageSeoResolver::DEFAULT_DESCRIPTION, 'Paylaşım başlığı', HomepageSeoResolver::DEFAULT_DESCRIPTION, 'hero-world-clean');
        $this->assertAuditCount(2);
        $this->assertLastAuditChangedFields(['title', 'description', 'social_title', 'social_image']);

        self::getClient($saOneClient);
        [$saveToken, $formVersion] = $this->seoFormState($saOneClient);
        self::assertSame('2', $formVersion);
        $saOneClient->request('POST', '/yonetim/bolum/seo', [
            '_token' => $saveToken,
            'expected_version' => '2',
            'seo_title' => 'Testlig "Özel" & Daha',
            'seo_description' => 'Açıklama & "tırnak" denemesi',
            'seo_social_title' => '',
            'seo_social_description' => '',
            'seo_social_image' => 'hero-world-clean',
        ]);
        self::assertResponseStatusCodeSame(303);

        self::getClient($anon);
        $anon->request('GET', '/');
        $html = (string) $anon->getResponse()->getContent();
        self::assertStringContainsString('<title>Testlig &quot;Özel&quot; &amp; Daha</title>', $html);
        self::assertStringContainsString('property="og:title" content="Testlig &quot;Özel&quot; &amp; Daha"', $html);
        self::assertStringContainsString('name="description" content="Açıklama &amp; &quot;tırnak&quot; denemesi"', $html);
        self::assertSelectorTextContains('section.hp-hero h1', 'Öğrenmek için');
        $this->assertAuditCount(3);

        // Step 5: Reset requires CSRF and the current version; afterwards the
        // anonymous homepage is back to today's defaults and nothing else moved.
        self::getClient($saOneClient);
        [$resetToken, $formVersion] = $this->seoFormState($saOneClient, reset: true);
        self::assertSame('3', $formVersion);
        $saOneClient->request('POST', '/yonetim/bolum/seo/sifirla', [
            '_token' => 'invalid-token',
            'expected_version' => '3',
        ]);
        self::assertResponseStatusCodeSame(403);
        $saOneClient->request('POST', '/yonetim/bolum/seo/sifirla', [
            '_token' => $resetToken,
            'expected_version' => '1',
        ]);
        self::assertResponseStatusCodeSame(409);
        $saOneClient->request('POST', '/yonetim/bolum/seo/sifirla', [
            '_token' => $resetToken,
            'expected_version' => '3',
        ]);
        self::assertResponseStatusCodeSame(303);
        $this->assertSeoRowCount(0);
        $this->assertAuditCount(4);
        $this->assertLastAuditIsReset();

        self::getClient($anon);
        $anon->request('GET', '/');
        $this->assertHomepageSeo($anon, HomepageSeoResolver::DEFAULT_TITLE, HomepageSeoResolver::DEFAULT_DESCRIPTION, HomepageSeoResolver::DEFAULT_TITLE, HomepageSeoResolver::DEFAULT_DESCRIPTION, 'hero-world-clean');
        self::assertSame($catalogOgTitle, $this->catalogOgTitle($anon));
        $this->assertOtherSettingsUntouched();
    }

    public function testCorruptRecordFallsBackToDefaults(): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $now = new \DateTimeImmutable('2026-12-03 09:00:00');
        $em->getConnection()->executeStatement(
            'INSERT INTO homepage_seo_settings (id, settings_key, seo_config, version, updated_by_id, created_at, updated_at)
             VALUES (:id, :key, :config, 7, NULL, :created, :updated)',
            [
                'id' => Uuid::v7()->toBinary(),
                'key' => 'homepage',
                'config' => json_encode([
                    'title' => '<b>Bozuk</b>',
                    'description' => str_repeat('x', HomepageSeoResolver::DESCRIPTION_MAX_LENGTH + 5),
                    'social_title' => 'Geçerli paylaşım başlığı',
                    'social_description' => 42,
                    'social_image' => 'olmayan-gorsel',
                ], \JSON_THROW_ON_ERROR),
                'created' => $now,
                'updated' => $now,
            ],
            [
                'created' => 'datetime_immutable',
                'updated' => 'datetime_immutable',
            ],
        );
        self::ensureKernelShutdown();

        $anon = $this->browser();
        $anon->request('GET', '/');
        self::assertResponseIsSuccessful();
        // Per-field fallback: the one valid field survives, everything else defaults.
        $this->assertHomepageSeo($anon, HomepageSeoResolver::DEFAULT_TITLE, HomepageSeoResolver::DEFAULT_DESCRIPTION, 'Geçerli paylaşım başlığı', HomepageSeoResolver::DEFAULT_DESCRIPTION, 'hero-world-clean');
    }

    private function assertHomepageSeo(
        KernelBrowser $client,
        string $title,
        string $description,
        string $socialTitle,
        string $socialDescription,
        string $imageKey,
    ): void {
        $crawler = $client->getCrawler();
        self::assertSame(1, $crawler->filter('head > title')->count(), 'exactly one <title>');
        self::assertSame($title, $crawler->filter('head > title')->text());
        self::assertSame(1, $crawler->filter('head > meta[name="description"]')->count(), 'exactly one meta description');
        self::assertSame($description, (string) $crawler->filter('head > meta[name="description"]')->attr('content'));
        self::assertSame(1, $crawler->filter('head > meta[property="og:title"]')->count(), 'exactly one og:title');
        self::assertSame($socialTitle, (string) $crawler->filter('head > meta[property="og:title"]')->attr('content'));
        self::assertSame(1, $crawler->filter('head > meta[property="og:description"]')->count(), 'exactly one og:description');
        self::assertSame($socialDescription, (string) $crawler->filter('head > meta[property="og:description"]')->attr('content'));
        self::assertSame(1, $crawler->filter('head > meta[property="og:image"]')->count(), 'exactly one og:image');
        $imageUrl = (string) $crawler->filter('head > meta[property="og:image"]')->attr('content');
        self::assertStringStartsWith('http', $imageUrl);
        self::assertStringEndsWith('/images/homepage-preview/'.$imageKey.'.png', $imageUrl);
        self::assertSame($socialTitle, (string) $crawler->filter('head > meta[name="twitter:title"]')->attr('content'));
        self::assertSame($imageUrl, (string) $crawler->filter('head > meta[name="twitter:image"]')->attr('content'));
        self::assertSame('summary_large_image', (string) $crawler->filter('head > meta[name="twitter:card"]')->attr('content'));
    }

    private function catalogOgTitle(KernelBrowser $client): ?string
    {
        self::getClient($client);
        $crawler = $client->request('GET', '/dersler');
        self::assertResponseIsSuccessful();
        $node = $crawler->filter('head > meta[property="og:title"]');
        self::assertGreaterThan(0, $node->count());

        return $node->attr('content');
    }

    /**
     * @return array{0: string, 1: string} CSRF token and expected version rendered in the form
     */
    private function seoFormState(KernelBrowser $client, bool $reset = false): array
    {
        self::getClient($client);
        $crawler = $client->request('GET', '/yonetim/bolum/seo');
        self::assertResponseIsSuccessful();
        if ($reset) {
            $form = $crawler->filter('form[action="/yonetim/bolum/seo/sifirla"]');
            self::assertGreaterThan(0, $form->count(), 'reset form is rendered while a record exists');

            return [
                (string) $form->filter('input[name="_token"]')->attr('value'),
                (string) $form->filter('input[name="expected_version"]')->attr('value'),
            ];
        }

        return [
            (string) $crawler->filter('form.admin-seo-form input[name="_token"]')->attr('value'),
            (string) $crawler->filter('form.admin-seo-form input[name="expected_version"]')->attr('value'),
        ];
    }

    private function assertSeoRowCount(int $expected): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $count = (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM homepage_seo_settings');
        self::assertSame($expected, $count);
        self::ensureKernelShutdown();
    }

    private function assertOtherSettingsUntouched(): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $conn = $em->getConnection();
        $schema = $conn->createSchemaManager();
        if ($schema->tablesExist(['hero_slide_layouts'])) {
            self::assertSame(0, (int) $conn->fetchOne('SELECT COUNT(*) FROM hero_slide_layouts'));
        }
        if ($schema->tablesExist(['homepage_section_layouts'])) {
            self::assertSame(0, (int) $conn->fetchOne('SELECT COUNT(*) FROM homepage_section_layouts'));
        }
        if ($schema->tablesExist(['menu_footer_layouts'])) {
            self::assertSame(0, (int) $conn->fetchOne('SELECT COUNT(*) FROM menu_footer_layouts'));
        }
        self::ensureKernelShutdown();
    }

    private function assertAuditCount(int $expected): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $count = (int) $em->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM security_audit_events WHERE action = 'homepage_seo_updated'",
        );
        self::assertSame($expected, $count);
        self::ensureKernelShutdown();
    }

    /**
     * @param list<string> $expectedFields
     */
    private function assertLastAuditChangedFields(array $expectedFields): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $rows = $em->getConnection()->fetchFirstColumn(
            "SELECT metadata FROM security_audit_events WHERE action = 'homepage_seo_updated'",
        );
        self::assertNotSame([], $rows);
        $last = end($rows);
        self::assertIsString($last);
        $decoded = json_decode($last, true);
        self::assertIsArray($decoded);
        self::assertSame('homepage_seo_settings', $decoded['resource_type'] ?? null);
        foreach ($expectedFields as $field) {
            self::assertContains($field, $decoded['changed_fields'] ?? []);
        }
        // Raw title/description text must never reach the audit log.
        self::assertStringNotContainsString('Paylaşım başlığı', $last);
        self::assertStringNotContainsString('Özel arama başlığı', $last);
        self::assertArrayNotHasKey('title', $decoded);
        self::assertArrayNotHasKey('description', $decoded);
        self::ensureKernelShutdown();
    }

    private function assertLastAuditIsReset(): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $rows = $em->getConnection()->fetchFirstColumn(
            "SELECT metadata FROM security_audit_events WHERE action = 'homepage_seo_updated'",
        );
        $resetAudits = 0;
        foreach ($rows as $metadata) {
            self::assertIsString($metadata);
            $decoded = json_decode($metadata, true);
            self::assertIsArray($decoded);
            self::assertSame('homepage_seo_settings', $decoded['resource_type'] ?? null);
            if (true === ($decoded['reset_to_default'] ?? false)) {
                ++$resetAudits;
            }
        }
        self::assertSame(1, $resetAudits);
        self::ensureKernelShutdown();
    }

    private function browser(): KernelBrowser
    {
        self::ensureKernelShutdown();

        return static::createClient();
    }

    private function createUser(string $email, UserRole $role, bool $verified = true): User
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var UserFactory $factory */
        $factory = static::getContainer()->get(UserFactory::class);
        $initial = $role->isPrivilegedBootstrapRole() ? UserRole::Teacher : $role;
        $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', 'Ad', 'Yonetici', $initial);
        if ($verified) {
            $user->markEmailVerified(new \DateTimeImmutable('2026-01-01 00:00:00'));
            $user->transitionTo(UserStatus::Active);
        }
        if ($initial !== $role) {
            $user->addGlobalRole($role);
        }
        /** @var UserRepository $users */
        $users = static::getContainer()->get(UserRepository::class);
        $users->save($user);
        self::ensureKernelShutdown();

        return $user;
    }

    private function submitLogin(KernelBrowser $client, string $email): void
    {
        $crawler = $client->request('GET', '/giris');
        $client->submit($crawler->selectButton('Giriş yap')->form([
            '_username' => $email,
            '_password' => 'Guclu-Parola-123!',
        ]));
        $client->followRedirect();
    }

    private function cleanup(): void
    {
        try {
            self::ensureKernelShutdown();
            self::bootKernel();
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $conn = $em->getConnection();
            $schema = $conn->createSchemaManager();
            if ($schema->tablesExist(['homepage_seo_settings'])) {
                $conn->executeStatement('DELETE FROM homepage_seo_settings');
            }
            if ($schema->tablesExist(['security_audit_events'])) {
                $conn->executeStatement("DELETE FROM security_audit_events WHERE action = 'homepage_seo_updated'");
            }
            if ($schema->tablesExist(['users'])) {
                $conn->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'seo_%@example.com'");
            }
            if ($conn->isConnected()) {
                $conn->close();
            }
            self::ensureKernelShutdown();
        } catch (\Throwable) {
        }
    }
}
