<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Entity\User;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\UserRepository;
use App\Service\Contact\ContactSupportResolver;
use App\Service\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

final class AdminContactSupportFlowTest extends WebTestCase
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

    public function testEndToEndContactSupportFlow(): void
    {
        $saOne = $this->createUser('contact_sa1@example.com', UserRole::SuperAdmin);
        $saTwo = $this->createUser('contact_sa2@example.com', UserRole::SuperAdmin);
        $admin = $this->createUser('contact_admin@example.com', UserRole::Admin);
        $moderator = $this->createUser('contact_mod@example.com', UserRole::Moderator);
        $teacher = $this->createUser('contact_teacher@example.com', UserRole::Teacher);
        $student = $this->createUser('contact_student@example.com', UserRole::Student);
        $unverifiedSa = $this->createUser('contact_unverified_sa@example.com', UserRole::SuperAdmin, verified: false);

        // Step 1: Without a record, /iletisim shows the honest empty state and footer links to it.
        $anon = $this->browser();
        $anon->request('GET', '/iletisim');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorExists('[data-testid="contact-empty"]');
        self::assertSelectorNotExists('[data-testid="contact-email"]');
        self::assertSelectorNotExists('[data-testid="contact-help-link"]');
        $anon->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[href="/iletisim"][data-testid="footer-contact-link"]');
        self::assertSelectorTextContains('[data-testid="footer-contact-link"]', 'İletişim');
        self::assertStringNotContainsString('İletişim · Hazırlanıyor', (string) $anon->getResponse()->getContent());
        $this->assertContactRowCount(0);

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
                self::assertSelectorNotExists('a[href="/yonetim/bolum/iletisim"]');
            }
            $client->request('GET', '/yonetim/bolum/iletisim');
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', '/yonetim/bolum/iletisim', [
                '_token' => 'invalid',
                'expected_version' => '0',
                'support_email' => 'yetkisiz@example.com',
            ]);
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', '/yonetim/bolum/iletisim/sifirla', [
                '_token' => 'invalid',
                'expected_version' => '0',
            ]);
            self::assertResponseStatusCodeSame(403);
        }
        $this->assertContactRowCount(0);

        $unverifiedLoginClient = $this->browser();
        $this->submitLogin($unverifiedLoginClient, $unverifiedSa->getEmail());
        $unverifiedLoginClient->request('GET', '/yonetim/bolum/iletisim');
        self::assertResponseRedirects('/giris');

        $unverifiedSessionClient = $this->browser();
        $unverifiedSessionClient->loginUser($unverifiedSa);
        $unverifiedSessionClient->request('GET', '/yonetim/bolum/iletisim');
        self::assertResponseStatusCodeSame(403);
        $unverifiedSessionClient->request('POST', '/yonetim/bolum/iletisim', [
            '_token' => 'invalid',
            'expected_version' => '0',
            'support_email' => 'yetkisiz@example.com',
        ]);
        self::assertResponseStatusCodeSame(403);

        self::getClient($anon);
        $anon->request('GET', '/yonetim/bolum/iletisim');
        self::assertResponseRedirects('/giris');
        $anon->request('POST', '/yonetim/bolum/iletisim', ['support_email' => 'anon@example.com']);
        self::assertResponseRedirects('/giris');
        $anon->request('POST', '/yonetim/bolum/iletisim/sifirla');
        self::assertResponseRedirects('/giris');
        $this->assertContactRowCount(0);

        // Create and publish a help page for the picker.
        $saOneClient = $this->browser();
        $this->submitLogin($saOneClient, $saOne->getEmail());
        $saOneClient->request('GET', '/yonetim');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#panel-sidebar a[href="/yonetim/bolum/iletisim"]');

        $helpShowPath = $this->createAndPublishHelpPage($saOneClient, [
            'title' => 'Sentetik Yardım Sayfası',
            'slug' => 'sentetik-yardim',
            'summary' => 'Yardım sayfası özeti burada yer alır.',
            'body' => 'Yardım sayfası gövde metni burada yer alır ve yayımlanır.',
        ]);
        $helpPageId = $this->pageIdFromShowPath($saOneClient, $helpShowPath);

        $saOneCrawler = $saOneClient->request('GET', '/yonetim/bolum/iletisim');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('[data-testid="contact-settings-state"]', 'Kayıt yok');
        self::assertSelectorTextSame('[data-testid="contact-version"]', '0');
        self::assertSame('', (string) $saOneCrawler->filter('[data-testid="contact-support-email"]')->attr('value'));
        self::assertSelectorExists(\sprintf('select[data-testid="contact-help-page"] option[value="%s"]', $helpPageId));

        $saOneClient->request('POST', '/yonetim/bolum/iletisim', [
            'expected_version' => '0',
            'support_email' => 'csrf-deneme@example.com',
        ]);
        self::assertResponseStatusCodeSame(403);
        [$saveToken] = $this->contactFormState($saOneClient);
        $saOneClient->request('POST', '/yonetim/bolum/iletisim', [
            '_token' => 'invalid-token',
            'expected_version' => '0',
            'support_email' => 'csrf-deneme@example.com',
        ]);
        self::assertResponseStatusCodeSame(403);
        $this->assertContactRowCount(0);

        // First-save race: both SuperAdmins saw version 0; the second save loses with 409.
        $saTwoClient = $this->browser();
        $this->submitLogin($saTwoClient, $saTwo->getEmail());
        $saTwoClient->request('GET', '/yonetim/bolum/iletisim');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-testid="contact-version"]', '0');

        self::getClient($saOneClient);
        [$saveToken] = $this->contactFormState($saOneClient);
        $saOneClient->request('POST', '/yonetim/bolum/iletisim', [
            '_token' => $saveToken,
            'expected_version' => '0',
            'support_email' => 'Destek.Kanal@Example.COM',
            'support_description' => 'Sentetik destek açıklaması burada.',
            'help_page_id' => $helpPageId,
        ]);
        self::assertResponseStatusCodeSame(303);
        $this->assertContactRowCount(1);

        self::getClient($saTwoClient);
        [$saTwoToken] = $this->contactFormState($saTwoClient);
        $saTwoClient->request('POST', '/yonetim/bolum/iletisim', [
            '_token' => $saTwoToken,
            'expected_version' => '0',
            'support_email' => 'yarisi-kaybeden@example.com',
            'support_description' => '',
            'help_page_id' => '',
        ]);
        self::assertResponseStatusCodeSame(409);

        // Step 3: Anonymous visitor sees the saved channels via footer and /iletisim.
        self::getClient($anon);
        $anon->request('GET', '/');
        self::assertResponseIsSuccessful();
        $anon->clickLink('İletişim');
        self::assertResponseIsSuccessful();
        self::assertSame('/iletisim', (string) parse_url((string) $anon->getRequest()->getUri(), \PHP_URL_PATH));
        self::assertSelectorTextContains('[data-testid="contact-description"]', 'Sentetik destek açıklaması burada.');
        self::assertSelectorTextSame('[data-testid="contact-email"]', 'destek.kanal@example.com');
        self::assertSame('mailto:destek.kanal@example.com', (string) $anon->getCrawler()->filter('[data-testid="contact-email"]')->attr('href'));
        self::assertSelectorTextContains('[data-testid="contact-help-link"]', 'Sentetik Yardım Sayfası');
        self::assertSame('/sayfalar/sentetik-yardim', (string) $anon->getCrawler()->filter('[data-testid="contact-help-link"]')->attr('href'));
        $anon->clickLink('Sentetik Yardım Sayfası');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Sentetik Yardım Sayfası');

        // Invalid forms never write partially; HTML escaping stays correct.
        self::getClient($saOneClient);
        foreach ([
            'multi recipient' => ['support_email' => 'a@example.com,b@example.com'],
            'mailto query' => ['support_email' => 'destek@example.com?subject=x'],
            'html email' => ['support_email' => '<b>destek@example.com</b>'],
            'free url' => ['support_email' => 'https://example.com'],
            'newline' => ['support_email' => "destek@example.com\nextra@example.com"],
            'long description' => ['support_description' => str_repeat('a', ContactSupportResolver::DESCRIPTION_MAX_LENGTH + 1)],
            'html description' => ['support_description' => 'Açıklama <script>alert(1)</script>'],
            'unpublished help' => ['help_page_id' => Uuid::v7()->toRfc4122()],
        ] as $case => $overrides) {
            [$token] = $this->contactFormState($saOneClient);
            $saOneClient->request('POST', '/yonetim/bolum/iletisim', array_merge([
                '_token' => $token,
                'expected_version' => '1',
                'support_email' => 'destek.kanal@example.com',
                'support_description' => 'Sentetik destek açıklaması burada.',
                'help_page_id' => $helpPageId,
            ], $overrides));
            self::assertResponseStatusCodeSame(422, $case);
        }

        [$token] = $this->contactFormState($saOneClient);
        $saOneClient->request('POST', '/yonetim/bolum/iletisim', [
            '_token' => $token,
            'support_email' => 'surumsuz@example.com',
            'help_page_id' => $helpPageId,
        ]);
        self::assertResponseStatusCodeSame(422);

        self::getClient($anon);
        $anon->request('GET', '/iletisim');
        self::assertSelectorTextSame('[data-testid="contact-email"]', 'destek.kanal@example.com');
        $this->assertAuditCount(1);

        // Escape-sensitive values render safely in visitor HTML.
        self::getClient($saOneClient);
        [$saveToken] = $this->contactFormState($saOneClient);
        $saOneClient->request('POST', '/yonetim/bolum/iletisim', [
            '_token' => $saveToken,
            'expected_version' => '1',
            'support_email' => 'quote&amp@example.com',
            'support_description' => 'Açıklama & "tırnak" denemesi',
            'help_page_id' => $helpPageId,
        ]);
        // Invalid email (ampersand) must 422 without writing.
        self::assertResponseStatusCodeSame(422);

        [$saveToken] = $this->contactFormState($saOneClient);
        $saOneClient->request('POST', '/yonetim/bolum/iletisim', [
            '_token' => $saveToken,
            'expected_version' => '1',
            'support_email' => 'destek.kanal@example.com',
            'support_description' => 'Açıklama & "tırnak" denemesi',
            'help_page_id' => $helpPageId,
        ]);
        self::assertResponseStatusCodeSame(303);
        $this->assertAuditCount(2);

        self::getClient($anon);
        $anon->request('GET', '/iletisim');
        $html = (string) $anon->getResponse()->getContent();
        self::assertStringContainsString('Açıklama &amp; &quot;tırnak&quot; denemesi', $html);
        self::assertStringContainsString('mailto:destek.kanal@example.com', $html);
        self::assertStringNotContainsString('mailto:quote', $html);

        // Unpublish help page: help link disappears; email remains.
        self::getClient($saOneClient);
        $this->unpublishViaShowPage($saOneClient, $helpShowPath);

        self::getClient($anon);
        $anon->request('GET', '/iletisim');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-testid="contact-email"]', 'destek.kanal@example.com');
        self::assertSelectorNotExists('[data-testid="contact-help-link"]');

        // Saving the unpublished help target again must fail; clearing it succeeds.
        self::getClient($saOneClient);
        [$token] = $this->contactFormState($saOneClient);
        $saOneClient->request('POST', '/yonetim/bolum/iletisim', [
            '_token' => $token,
            'expected_version' => '2',
            'support_email' => 'destek.kanal@example.com',
            'support_description' => 'Açıklama & "tırnak" denemesi',
            'help_page_id' => $helpPageId,
        ]);
        self::assertResponseStatusCodeSame(422);

        [$token] = $this->contactFormState($saOneClient);
        $saOneClient->request('POST', '/yonetim/bolum/iletisim', [
            '_token' => $token,
            'expected_version' => '2',
            'support_email' => 'destek.kanal@example.com',
            'support_description' => 'Açıklama & "tırnak" denemesi',
            'help_page_id' => '',
        ]);
        self::assertResponseStatusCodeSame(303);

        // Step 5: Reset restores the empty visitor state; other settings stay untouched.
        self::getClient($saOneClient);
        [$resetToken, $formVersion] = $this->contactFormState($saOneClient, reset: true);
        self::assertSame('3', $formVersion);
        $saOneClient->request('POST', '/yonetim/bolum/iletisim/sifirla', [
            '_token' => 'invalid-token',
            'expected_version' => '3',
        ]);
        self::assertResponseStatusCodeSame(403);
        $saOneClient->request('POST', '/yonetim/bolum/iletisim/sifirla', [
            '_token' => $resetToken,
            'expected_version' => '1',
        ]);
        self::assertResponseStatusCodeSame(409);
        $saOneClient->request('POST', '/yonetim/bolum/iletisim/sifirla', [
            '_token' => $resetToken,
            'expected_version' => '3',
        ]);
        self::assertResponseStatusCodeSame(303);
        $this->assertContactRowCount(0);
        $this->assertAuditCount(4);
        $this->assertLastAuditIsReset();

        self::getClient($anon);
        $anon->request('GET', '/iletisim');
        self::assertSelectorExists('[data-testid="contact-empty"]');
        self::assertSelectorNotExists('[data-testid="contact-email"]');
        $anon->request('GET', '/');
        self::assertSelectorExists('a[href="/iletisim"][data-testid="footer-contact-link"]');
        self::assertSelectorExists('a[href="/gizlilik"]');
        self::assertSelectorExists('a[href="/blog"]');
        $this->assertOtherSettingsUntouched();
    }

    /**
     * @param array{title: string, slug: string, summary: string, body: string} $fields
     */
    private function createAndPublishHelpPage(KernelBrowser $sa, array $fields): string
    {
        self::getClient($sa);
        $sa->request('GET', '/yonetim/bolum/sayfalar/yeni');
        self::assertResponseIsSuccessful();
        $sa->submit($sa->getCrawler()->selectButton('Taslağı kaydet')->form($fields));
        self::assertResponseStatusCodeSame(303);
        $sa->followRedirect();
        $showPath = (string) parse_url((string) $sa->getRequest()->getUri(), \PHP_URL_PATH);
        $this->publishViaShowPage($sa, $showPath);

        return $showPath;
    }

    private function publishViaShowPage(KernelBrowser $sa, string $showPath): void
    {
        self::getClient($sa);
        $sa->request('GET', $showPath);
        self::assertResponseIsSuccessful();
        $sa->submit($sa->getCrawler()->selectButton('Yayımla')->form());
        self::assertResponseStatusCodeSame(303);
        $sa->followRedirect();
    }

    private function unpublishViaShowPage(KernelBrowser $sa, string $showPath): void
    {
        self::getClient($sa);
        $sa->request('GET', $showPath);
        self::assertResponseIsSuccessful();
        $sa->submit($sa->getCrawler()->selectButton('Yayından kaldır')->form());
        self::assertResponseStatusCodeSame(303);
        $sa->followRedirect();
    }

    private function pageIdFromShowPath(KernelBrowser $sa, string $showPath): string
    {
        unset($sa);
        $parts = explode('/', trim($showPath, '/'));
        $id = (string) end($parts);
        self::assertTrue(Uuid::isValid($id), 'show path must end with a page UUID');

        return Uuid::fromString($id)->toRfc4122();
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function contactFormState(KernelBrowser $client, bool $reset = false): array
    {
        self::getClient($client);
        $crawler = $client->request('GET', '/yonetim/bolum/iletisim');
        self::assertResponseIsSuccessful();
        if ($reset) {
            $form = $crawler->filter('form[action="/yonetim/bolum/iletisim/sifirla"]');
            self::assertGreaterThan(0, $form->count(), 'reset form is rendered while a record exists');

            return [
                (string) $form->filter('input[name="_token"]')->attr('value'),
                (string) $form->filter('input[name="expected_version"]')->attr('value'),
            ];
        }

        return [
            (string) $crawler->filter('form.admin-contact-form input[name="_token"]')->attr('value'),
            (string) $crawler->filter('form.admin-contact-form input[name="expected_version"]')->attr('value'),
        ];
    }

    private function assertContactRowCount(int $expected): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $count = (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM contact_support_settings');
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
        if ($schema->tablesExist(['homepage_seo_settings'])) {
            self::assertSame(0, (int) $conn->fetchOne('SELECT COUNT(*) FROM homepage_seo_settings'));
        }
        if ($schema->tablesExist(['hero_slide_layouts'])) {
            self::assertSame(0, (int) $conn->fetchOne('SELECT COUNT(*) FROM hero_slide_layouts'));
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
            "SELECT COUNT(*) FROM security_audit_events WHERE action = 'contact_support_updated'",
        );
        self::assertSame($expected, $count);
        self::ensureKernelShutdown();
    }

    private function assertLastAuditIsReset(): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $rows = $em->getConnection()->fetchFirstColumn(
            "SELECT metadata FROM security_audit_events WHERE action = 'contact_support_updated'",
        );
        $resetAudits = 0;
        foreach ($rows as $metadata) {
            self::assertIsString($metadata);
            $decoded = json_decode($metadata, true);
            self::assertIsArray($decoded);
            self::assertSame('contact_support_settings', $decoded['resource_type'] ?? null);
            self::assertStringNotContainsString('destek.kanal@example.com', $metadata);
            self::assertStringNotContainsString('Sentetik destek', $metadata);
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
            if ($schema->tablesExist(['contact_support_settings'])) {
                $conn->executeStatement('DELETE FROM contact_support_settings');
            }
            if ($schema->tablesExist(['site_pages'])) {
                $conn->executeStatement("DELETE FROM site_pages WHERE slug LIKE 'sentetik-%' OR title LIKE 'Sentetik%'");
            }
            if ($schema->tablesExist(['security_audit_events'])) {
                $conn->executeStatement("DELETE FROM security_audit_events WHERE action = 'contact_support_updated'");
                $conn->executeStatement("DELETE FROM security_audit_events WHERE action LIKE 'site_page_%' AND metadata LIKE '%sentetik%'");
            }
            if ($schema->tablesExist(['users'])) {
                $conn->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'contact_%@example.com'");
            }
            if ($conn->isConnected()) {
                $conn->close();
            }
            self::ensureKernelShutdown();
        } catch (\Throwable) {
        }
    }
}
