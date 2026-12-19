<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Entity\SitePage;
use App\Entity\User;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Navigation\MenuFooterCatalog;
use App\Repository\UserRepository;
use App\Service\SitePage\SitePageManager;
use App\Service\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Uid\Uuid;

/**
 * M29-cms homepage Yakında slots: Hakkımızda from Menu/Footer layout_config.about_page_id,
 * Yardım from Contact/Support help_page_id (#257). Same publication rules for both surfaces.
 */
final class AdminFooterAboutHelpFlowTest extends WebTestCase
{
    private const SUPPORT_EMAIL = 'sentetik.footer.destek@example.com';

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

    public function testAboutAndHelpAssignmentUnpublishClearSecurityAndDuplicates(): void
    {
        $sa = $this->createUser('footer_about_sa@example.com', UserRole::SuperAdmin);
        $admin = $this->createUser('footer_about_admin@example.com', UserRole::Admin);

        // Step 1: empty settings → placeholders + working İletişim.
        $anon = $this->browser();
        $crawler = $anon->request('GET', '/');
        $this->assertClientSuccessful($anon);
        self::assertGreaterThan(0, $crawler->filter('[data-testid="footer-about-placeholder"]')->count());
        self::assertGreaterThan(0, $crawler->filter('[data-testid="footer-help-placeholder"]')->count());
        self::assertSame(0, $crawler->filter('[data-testid="footer-about-link"]')->count());
        self::assertSame(0, $crawler->filter('[data-testid="footer-help-link"]')->count());
        self::assertSame('/iletisim', (string) $crawler->filter('[data-testid="footer-contact-link"]')->attr('href'));
        self::assertStringContainsString('Hakkımızda · Hazırlanıyor', $crawler->filter('[data-testid="footer-about-placeholder"]')->text());
        self::assertStringContainsString('Yardım · Hazırlanıyor', $crawler->filter('[data-testid="footer-help-placeholder"]')->text());

        $crawler = $anon->request('GET', '/dersler');
        $this->assertClientSuccessful($anon);
        self::assertGreaterThan(0, $crawler->filter('[data-testid="footer-about-placeholder"]')->count());
        self::assertGreaterThan(0, $crawler->filter('[data-testid="footer-help-placeholder"]')->count());
        self::assertSame(0, $crawler->filter('[data-testid="footer-about-link"]')->count());
        self::assertSame(0, $crawler->filter('[data-testid="footer-help-link"]')->count());
        self::assertNotContains('Hakkımızda', $this->texts($crawler, 'footer a'));
        self::assertNotContains('Yardım', $this->texts($crawler, 'footer a'));

        // Step 2: SuperAdmin publishes two pages, assigns About via Menu/Footer, Help via Contact.
        $about = $this->createPage($sa, 'Sentetik Hakkımızda', 'sentetik-hakkimizda', true);
        $help = $this->createPage($sa, 'Sentetik Yardım Sayfası', 'sentetik-yardim', true);
        $aboutId = $about->getId()->toRfc4122();
        $helpId = $help->getId()->toRfc4122();
        $aboutPath = '/sayfalar/sentetik-hakkimizda';
        $helpPath = '/sayfalar/sentetik-yardim';
        $aboutKey = MenuFooterCatalog::pageKey($about->getId());

        $saClient = $this->browser();
        $this->submitLogin($saClient, 'footer_about_sa@example.com');

        $saClient->request('GET', '/yonetim/bolum/menu-footer');
        $this->assertClientSuccessful($saClient);
        $this->assertClientSelectorTextContains($saClient, '[data-testid="menu-footer-help-source-note"]', 'İletişim ve Destek');
        $aboutOptions = $saClient->getCrawler()
            ->filter('[data-testid="menu-footer-about-page"] option')
            ->each(static fn (Crawler $node): string => (string) $node->attr('value'));
        self::assertContains($aboutId, $aboutOptions);
        self::assertContains($helpId, $aboutOptions);
        self::assertContains('', $aboutOptions);

        $payload = $this->catalogPayload();
        $payload['about_page_id'] = $aboutId;
        // Also place the same About page in explore so duplicate suppression can be asserted.
        $payload['groups'][MenuFooterCatalog::GROUP_FOOTER_EXPLORE][] = $aboutKey;
        $payload['groups'][MenuFooterCatalog::GROUP_HEADER][] = $aboutKey;
        $this->submitMenuFooterForm($saClient, 0, $payload);
        $this->assertClientStatus($saClient, 303);
        $saClient->followRedirect();
        $this->assertClientSuccessful($saClient);
        self::assertSame($aboutId, (string) $saClient->getCrawler()->filter('[data-testid="menu-footer-about-page"] option[selected]')->attr('value'));

        $saClient->request('POST', '/yonetim/bolum/iletisim', [
            '_token' => $this->contactToken($saClient),
            'expected_version' => '0',
            'support_email' => self::SUPPORT_EMAIL,
            'support_description' => 'Sentetik footer yardım destek notu.',
            'help_page_id' => $helpId,
        ]);
        $this->assertClientStatus($saClient, 303);

        // Step 3: anonymous follows both footer links and /iletisim help; unrelated shells unchanged.
        $crawler = $anon->request('GET', '/');
        $this->assertClientSuccessful($anon);
        self::assertSame(0, $crawler->filter('[data-testid="footer-about-placeholder"]')->count());
        self::assertSame(0, $crawler->filter('[data-testid="footer-help-placeholder"]')->count());
        $aboutLink = $crawler->filter('[data-testid="footer-about-link"]');
        $helpLink = $crawler->filter('[data-testid="footer-help-link"]');
        self::assertSame(1, $aboutLink->count());
        self::assertSame(1, $helpLink->count());
        self::assertSame('Hakkımızda', trim($aboutLink->text()));
        self::assertSame('Yardım', trim($helpLink->text()));
        self::assertSame($aboutPath, (string) $aboutLink->attr('href'));
        self::assertSame($helpPath, (string) $helpLink->attr('href'));
        // Duplicate About target suppressed in Keşfet; header placement remains.
        self::assertSame(1, $crawler->filter('footer a[href="'.$aboutPath.'"]')->count());
        self::assertGreaterThan(0, $crawler->filter('nav[aria-label="Ana menü"] a[href="'.$aboutPath.'"]')->count());

        $anon->request('GET', $aboutPath);
        $this->assertClientSuccessful($anon);
        $this->assertClientSelectorTextContains($anon, 'h1', 'Sentetik Hakkımızda');

        $crawler = $anon->request('GET', '/iletisim');
        $this->assertClientSuccessful($anon);
        self::assertSame($helpPath, (string) $crawler->filter('[data-testid="contact-help-link"]')->attr('href'));
        $anon->clickLink('Sentetik Yardım Sayfası');
        $this->assertClientSuccessful($anon);
        $this->assertClientSelectorTextContains($anon, 'h1', 'Sentetik Yardım Sayfası');

        $crawler = $anon->request('GET', '/');
        $anon->click($crawler->filter('[data-testid="footer-help-link"]')->link());
        $this->assertClientSuccessful($anon);
        $this->assertClientSelectorTextContains($anon, 'h1', 'Sentetik Yardım Sayfası');

        // The shared footer shows the same Yakında slots on the catalog shell.
        $crawler = $anon->request('GET', '/dersler');
        $this->assertClientSuccessful($anon);
        self::assertSame($aboutPath, (string) $crawler->filter('[data-testid="footer-about-link"]')->attr('href'));
        self::assertSame($helpPath, (string) $crawler->filter('[data-testid="footer-help-link"]')->attr('href'));
        self::assertSame(1, $crawler->filter('footer a[href="'.$aboutPath.'"]')->count());

        // Title change must not replace the fixed footer labels.
        $this->renamePage($sa, $about->getId(), 'Yeni Hakkımızda Başlığı');
        $crawler = $anon->request('GET', '/');
        $this->assertClientSuccessful($anon);
        self::assertSame('Hakkımızda', trim($crawler->filter('[data-testid="footer-about-link"]')->text()));

        // Step 4: unpublish Help → footer + /iletisim hide link; direct URL 404; About stays; republish restores both.
        $this->changePublication($sa, $help->getId(), false);
        $crawler = $anon->request('GET', '/');
        $this->assertClientSuccessful($anon);
        self::assertSame(0, $crawler->filter('[data-testid="footer-help-link"]')->count());
        self::assertGreaterThan(0, $crawler->filter('[data-testid="footer-help-placeholder"]')->count());
        self::assertSame($aboutPath, (string) $crawler->filter('[data-testid="footer-about-link"]')->attr('href'));

        $crawler = $anon->request('GET', '/iletisim');
        $this->assertClientSuccessful($anon);
        self::assertSame(0, $crawler->filter('[data-testid="contact-help-link"]')->count());
        self::assertGreaterThan(0, $crawler->filter('[data-testid="contact-email"]')->count());

        $anon->request('GET', $helpPath);
        $this->assertClientStatus($anon, 404);

        $this->changePublication($sa, $help->getId(), true);
        $crawler = $anon->request('GET', '/');
        $this->assertClientSuccessful($anon);
        self::assertSame($helpPath, (string) $crawler->filter('[data-testid="footer-help-link"]')->attr('href'));
        $crawler = $anon->request('GET', '/iletisim');
        $this->assertClientSuccessful($anon);
        self::assertSame($helpPath, (string) $crawler->filter('[data-testid="contact-help-link"]')->attr('href'));

        // Unpublish About alone → placeholder; assignment remains until cleared; Help untouched.
        $this->changePublication($sa, $about->getId(), false);
        $crawler = $anon->request('GET', '/');
        $this->assertClientSuccessful($anon);
        self::assertSame(0, $crawler->filter('[data-testid="footer-about-link"]')->count());
        self::assertGreaterThan(0, $crawler->filter('[data-testid="footer-about-placeholder"]')->count());
        self::assertSame($helpPath, (string) $crawler->filter('[data-testid="footer-help-link"]')->attr('href'));
        $anon->request('GET', $aboutPath);
        $this->assertClientStatus($anon, 404);

        // Clear while unpublished (assignment may linger until cleared); Help/email stay intact.
        $saClient->request('GET', '/yonetim/bolum/menu-footer');
        $version = $this->currentVersion($saClient);
        $clearPayload = $this->catalogPayload();
        $clearPayload['about_page_id'] = '';
        $clearPayload['groups'][MenuFooterCatalog::GROUP_FOOTER_EXPLORE][] = $aboutKey;
        $clearPayload['groups'][MenuFooterCatalog::GROUP_HEADER][] = $aboutKey;
        $this->submitMenuFooterForm($saClient, $version, $clearPayload);
        $this->assertClientStatus($saClient, 303);

        // Unpublished page must not be accepted as a new Hakkımızda target.
        $saClient->request('GET', '/yonetim/bolum/menu-footer');
        $version = $this->currentVersion($saClient);
        $badPayload = $this->catalogPayload();
        $badPayload['about_page_id'] = $aboutId;
        $badPayload['groups'][MenuFooterCatalog::GROUP_FOOTER_EXPLORE][] = $aboutKey;
        $badPayload['groups'][MenuFooterCatalog::GROUP_HEADER][] = $aboutKey;
        $this->submitMenuFooterForm($saClient, $version, $badPayload);
        $this->assertClientStatus($saClient, 422);

        $crawler = $anon->request('GET', '/');
        $this->assertClientSuccessful($anon);
        self::assertGreaterThan(0, $crawler->filter('[data-testid="footer-about-placeholder"]')->count());
        self::assertSame($helpPath, (string) $crawler->filter('[data-testid="footer-help-link"]')->attr('href'));
        self::assertSame('/iletisim', (string) $crawler->filter('[data-testid="footer-contact-link"]')->attr('href'));

        $crawler = $anon->request('GET', '/iletisim');
        $this->assertClientSuccessful($anon);
        self::assertSame(self::SUPPORT_EMAIL, trim($crawler->filter('[data-testid="contact-email"]')->text()));
        self::assertSame($helpPath, (string) $crawler->filter('[data-testid="contact-help-link"]')->attr('href'));

        // Step 5: unauthorized POST / CSRF / stale version / unknown id / draft as new about target.
        $adminClient = $this->browser();
        $this->submitLogin($adminClient, 'footer_about_admin@example.com');
        $adminClient->request('GET', '/yonetim/bolum/menu-footer');
        $this->assertClientStatus($adminClient, 403);
        $adminClient->request('POST', '/yonetim/bolum/menu-footer', [
            '_token' => 'invalid',
            'expected_version' => '1',
            'about_page_id' => $helpId,
            'groups' => $payload['groups'],
            'visibility' => $payload['visibility'],
        ]);
        $this->assertClientStatus($adminClient, 403);

        $this->changePublication($sa, $about->getId(), true);
        $base = $this->catalogPayload();
        $groups = $base['groups'];
        $visibility = $base['visibility'];

        $saClient->request('GET', '/yonetim/bolum/menu-footer');
        $version = $this->currentVersion($saClient);
        $saClient->request('POST', '/yonetim/bolum/menu-footer', [
            'expected_version' => (string) $version,
            'about_page_id' => $aboutId,
            'groups' => $groups,
            'visibility' => $visibility,
        ]);
        $this->assertClientStatus($saClient, 403);

        $saClient->request('GET', '/yonetim/bolum/menu-footer');
        $token = (string) $saClient->getCrawler()->filter('form.aui-menu-footer-form input[name="_token"]')->attr('value');
        $version = $this->currentVersion($saClient);
        $saClient->request('POST', '/yonetim/bolum/menu-footer', [
            '_token' => $token,
            'expected_version' => (string) max(0, $version - 1),
            'about_page_id' => $aboutId,
            'groups' => $groups,
            'visibility' => $visibility,
        ]);
        $this->assertClientStatus($saClient, 409);

        $saClient->request('GET', '/yonetim/bolum/menu-footer');
        $token = (string) $saClient->getCrawler()->filter('form.aui-menu-footer-form input[name="_token"]')->attr('value');
        $version = $this->currentVersion($saClient);
        $saClient->request('POST', '/yonetim/bolum/menu-footer', [
            '_token' => $token,
            'expected_version' => (string) $version,
            'about_page_id' => Uuid::v7()->toRfc4122(),
            'groups' => $groups,
            'visibility' => $visibility,
        ]);
        $this->assertClientStatus($saClient, 422);

        $draft = $this->createPage($sa, 'Taslak Hakkımızda', 'taslak-hakkimizda', false);
        $saClient->request('GET', '/yonetim/bolum/menu-footer');
        $token = (string) $saClient->getCrawler()->filter('form.aui-menu-footer-form input[name="_token"]')->attr('value');
        $version = $this->currentVersion($saClient);
        $saClient->request('POST', '/yonetim/bolum/menu-footer', [
            '_token' => $token,
            'expected_version' => (string) $version,
            'about_page_id' => $draft->getId()->toRfc4122(),
            'groups' => $groups,
            'visibility' => $visibility,
        ]);
        $this->assertClientStatus($saClient, 422);

        // Clearing Help keeps support email; About stays cleared.
        $saClient->request('GET', '/yonetim/bolum/iletisim');
        $contactVersion = (int) trim($saClient->getCrawler()->filter('[data-testid="contact-version"]')->text());
        $contactToken = (string) $saClient->getCrawler()->filter('form.admin-contact-form input[name="_token"]')->attr('value');
        $saClient->request('POST', '/yonetim/bolum/iletisim', [
            '_token' => $contactToken,
            'expected_version' => (string) $contactVersion,
            'support_email' => self::SUPPORT_EMAIL,
            'support_description' => 'Sentetik footer yardım destek notu.',
            'help_page_id' => '',
        ]);
        $this->assertClientStatus($saClient, 303);

        $crawler = $anon->request('GET', '/');
        $this->assertClientSuccessful($anon);
        self::assertGreaterThan(0, $crawler->filter('[data-testid="footer-help-placeholder"]')->count());
        self::assertGreaterThan(0, $crawler->filter('[data-testid="footer-about-placeholder"]')->count());
        $crawler = $anon->request('GET', '/iletisim');
        $this->assertClientSuccessful($anon);
        self::assertSame(self::SUPPORT_EMAIL, trim($crawler->filter('[data-testid="contact-email"]')->text()));
        self::assertSame(0, $crawler->filter('[data-testid="contact-help-link"]')->count());
    }

    /**
     * @return array{groups: array<string, list<string>>, visibility: array<string, string>, about_page_id: string}
     */
    private function catalogPayload(): array
    {
        $groups = [];
        foreach (MenuFooterCatalog::groups() as $group) {
            $groups[$group->key] = MenuFooterCatalog::defaultKeysForGroup($group->key);
        }
        $visibility = [];
        foreach (MenuFooterCatalog::items() as $item) {
            $visibility[$item->key] = $item->defaultVisible ? '1' : '0';
        }

        return ['groups' => $groups, 'visibility' => $visibility, 'about_page_id' => ''];
    }

    /**
     * @param array{groups: array<string, list<string>>, visibility: array<string, string>, about_page_id?: string} $payload
     */
    private function submitMenuFooterForm(KernelBrowser $client, int $expectedVersion, array $payload): void
    {
        $crawler = $client->request('GET', '/yonetim/bolum/menu-footer');
        $token = (string) $crawler->filter('form.aui-menu-footer-form input[name="_token"]')->attr('value');
        $client->request('POST', '/yonetim/bolum/menu-footer', [
            '_token' => $token,
            'expected_version' => (string) $expectedVersion,
            'groups' => $payload['groups'],
            'visibility' => $payload['visibility'],
            'about_page_id' => $payload['about_page_id'] ?? '',
        ]);
    }

    private function contactToken(KernelBrowser $client): string
    {
        $crawler = $client->request('GET', '/yonetim/bolum/iletisim');
        $this->assertClientSuccessful($client);

        return (string) $crawler->filter('form.admin-contact-form input[name="_token"]')->attr('value');
    }

    private function assertClientStatus(KernelBrowser $client, int $expected): void
    {
        $response = $client->getResponse();
        self::assertSame(
            $expected,
            $response->getStatusCode(),
            \sprintf('Expected HTTP %d, got %d: %s', $expected, $response->getStatusCode(), substr((string) $response->getContent(), 0, 400)),
        );
    }

    private function assertClientSuccessful(KernelBrowser $client): void
    {
        $response = $client->getResponse();
        self::assertTrue(
            $response->isSuccessful(),
            \sprintf('Expected a successful response, got HTTP %d.', $response->getStatusCode()),
        );
    }

    private function assertClientSelectorTextContains(KernelBrowser $client, string $selector, string $needle): void
    {
        $node = $client->getCrawler()->filter($selector);
        self::assertGreaterThan(0, $node->count(), \sprintf('Selector "%s" not found.', $selector));
        self::assertStringContainsString($needle, $node->text());
    }

    private function currentVersion(KernelBrowser $client): int
    {
        return (int) trim($client->getCrawler()->filter('[data-testid="menu-footer-version"]')->text());
    }

    /**
     * @return list<string>
     */
    private function texts(Crawler $crawler, string $selector): array
    {
        return $crawler->filter($selector)->each(static fn (Crawler $node): string => trim($node->text()));
    }

    private function createPage(User $actor, string $title, string $slug, bool $publish): SitePage
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var SitePageManager $manager */
        $manager = static::getContainer()->get(SitePageManager::class);
        $page = $manager->createDraft(
            $actor,
            $title,
            $slug,
            'Footer Hakkımızda/Yardım zinciri için sentetik özet.',
            'Footer Hakkımızda/Yardım zinciri için sentetik gövde metni.',
        );
        if ($publish) {
            $page = $manager->publish($actor, $page->getId());
        }
        self::ensureKernelShutdown();

        return $page;
    }

    private function changePublication(User $actor, Uuid $pageId, bool $publish): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var SitePageManager $manager */
        $manager = static::getContainer()->get(SitePageManager::class);
        if ($publish) {
            $manager->publish($actor, $pageId);
        } else {
            $manager->unpublish($actor, $pageId);
        }
        self::ensureKernelShutdown();
    }

    private function renamePage(User $actor, Uuid $pageId, string $title): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var SitePageManager $manager */
        $manager = static::getContainer()->get(SitePageManager::class);
        $page = $manager->unpublish($actor, $pageId);
        $manager->update(
            $actor,
            $pageId,
            $title,
            $page->getSlug(),
            $page->getSummary(),
            $page->getBody(),
            $page->getVersion(),
            $page->getStatus(),
        );
        $manager->publish($actor, $pageId);
        self::ensureKernelShutdown();
    }

    private function browser(): KernelBrowser
    {
        self::ensureKernelShutdown();

        return static::createClient();
    }

    private function createUser(string $email, UserRole $role): User
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var UserFactory $factory */
        $factory = static::getContainer()->get(UserFactory::class);
        $initial = $role->isPrivilegedBootstrapRole() ? UserRole::Teacher : $role;
        $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', 'Ad', 'Yonetici', $initial);
        $user->markEmailVerified(new \DateTimeImmutable('2026-01-01 00:00:00'));
        $user->transitionTo(UserStatus::Active);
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
            if ($schema->tablesExist(['menu_footer_layouts'])) {
                $conn->executeStatement('DELETE FROM menu_footer_layouts');
            }
            if ($schema->tablesExist(['contact_support_settings'])) {
                $conn->executeStatement('DELETE FROM contact_support_settings');
            }
            if ($schema->tablesExist(['site_pages'])) {
                $conn->executeStatement('DELETE FROM site_pages');
            }
            if ($schema->tablesExist(['security_audit_events'])) {
                $conn->executeStatement("DELETE FROM security_audit_events WHERE action IN ('menu_footer_updated', 'contact_support_updated', 'site_page_created', 'site_page_published', 'site_page_unpublished', 'site_page_updated')");
            }
            if ($schema->tablesExist(['users'])) {
                $conn->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'footer_about_%@example.com'");
            }
            if ($conn->isConnected()) {
                $conn->close();
            }
            self::ensureKernelShutdown();
        } catch (\Throwable) {
        }
    }
}
