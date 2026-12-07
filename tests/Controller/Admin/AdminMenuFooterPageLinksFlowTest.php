<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Entity\SitePage;
use App\Entity\User;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Navigation\MenuFooterCatalog;
use App\Repository\HomepageSectionLayoutRepository;
use App\Repository\UserRepository;
use App\Service\SitePage\SitePageManager;
use App\Service\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * M29-cms page-to-menu/footer linkage: published SitePages placed into the header and footer
 * groups follow the live publication state on visitor shells, stay removable while offline,
 * and only ever join a group while published at save time.
 */
final class AdminMenuFooterPageLinksFlowTest extends WebTestCase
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

    public function testPagePlacementLifecycleSecurityValidationConflictAndRestore(): void
    {
        $sa = $this->createUser('menu_link_sa@example.com', UserRole::SuperAdmin);
        $admin = $this->createUser('menu_link_admin@example.com', UserRole::Admin);

        // Two pages exist: one will be published and linked, one stays a draft.
        $published = $this->createPage($sa, 'Bağlantı Sayfası Alfa', 'baglanti-sayfasi-alfa', true);
        $draft = $this->createPage($sa, 'Taslak Sayfa Beta', 'taslak-sayfa-beta', false);
        $publishedKey = MenuFooterCatalog::pageKey($published->getId());
        $draftKey = MenuFooterCatalog::pageKey($draft->getId());
        $publishedPath = '/sayfalar/baglanti-sayfasi-alfa';

        // The picker offers only the published page; the draft stays invisible there.
        $saClient = $this->browser();
        $this->submitLogin($saClient, 'menu_link_sa@example.com');
        $saClient->request('GET', '/yonetim/bolum/menu-footer');
        $this->assertClientSuccessful($saClient);
        $this->assertClientSelectorTextContains($saClient, '[data-testid="menu-footer-page-note"]', 'yeniden yayımlanırsa bağlantı önceki konumunda');
        $pickerOptions = $saClient->getCrawler()
            ->filter('[data-testid="menu-footer-page-add-header"] option')
            ->each(static fn (Crawler $node): string => (string) $node->attr('value'));
        self::assertContains($publishedKey, $pickerOptions);
        self::assertNotContains($draftKey, $pickerOptions);

        // Anonymous shells show neither page before any placement is saved.
        $anon = $this->browser();
        $crawler = $anon->request('GET', '/');
        $this->assertClientSuccessful($anon);
        self::assertSame([], $this->attrs($crawler, 'nav[aria-label="Ana menü"] a[href="'.$publishedPath.'"]'));
        self::assertSame([], $this->attrs($crawler, 'footer a[href="'.$publishedPath.'"]'));

        // Save: the page joins the header (before Sınıflar) and the footer explore group.
        $payload = $this->defaultPayload();
        array_splice($payload['groups'][MenuFooterCatalog::GROUP_HEADER], 1, 0, [$publishedKey]);
        $payload['groups'][MenuFooterCatalog::GROUP_FOOTER_EXPLORE][] = $publishedKey;
        $this->submitMenuFooterForm($saClient, 0, $payload);
        $this->assertClientStatus($saClient, 303);

        $crawler = $anon->request('GET', '/');
        $this->assertClientSuccessful($anon);
        self::assertSame(
            ['/', $publishedPath, '/dersler', '/haberler'],
            $this->attrs($crawler, 'nav[aria-label="Ana menü"] a'),
        );
        self::assertGreaterThan(0, $crawler->filter('footer a[href="'.$publishedPath.'"]')->count());
        $anon->request('GET', $publishedPath);
        $this->assertClientSuccessful($anon);

        // The public shell footer exposes the same target as well.
        $crawler = $anon->request('GET', '/haberler');
        $this->assertClientSuccessful($anon);
        self::assertGreaterThan(0, $crawler->filter('footer a[href="'.$publishedPath.'"]')->count());

        // Unpublishing hides both links on the next anonymous request and closes the detail,
        // while the admin screen keeps the stored placement marked as not published.
        $this->changePublication($sa, $published->getId(), false);
        $crawler = $anon->request('GET', '/');
        $this->assertClientSuccessful($anon);
        self::assertSame([], $this->attrs($crawler, 'nav[aria-label="Ana menü"] a[href="'.$publishedPath.'"]'));
        self::assertSame([], $this->attrs($crawler, 'footer a[href="'.$publishedPath.'"]'));
        $anon->request('GET', $publishedPath);
        $this->assertClientStatus($anon, 404);

        $saClient->request('GET', '/yonetim/bolum/menu-footer');
        $this->assertClientSuccessful($saClient);
        $this->assertClientSelectorTextContains($saClient, '[data-testid="menu-footer-page-unpublished-'.$publishedKey.'"]', 'Yayında değil');
        $versionOffline = $this->currentVersion($saClient);

        // While offline, an unrelated edit can be saved and the placement is preserved.
        $keepPayload = $this->storedGroupsPayload($saClient);
        $keepPayload['visibility']['header_news'] = '0';
        $this->submitMenuFooterForm($saClient, $versionOffline, $keepPayload);
        $this->assertClientStatus($saClient, 303);
        $saClient->request('GET', '/yonetim/bolum/menu-footer');
        $this->assertClientSelectorExists($saClient, '[data-testid="menu-footer-page-unpublished-'.$publishedKey.'"]');
        $versionOffline = $this->currentVersion($saClient);

        // But the unpublished page cannot be placed into a *new* group while offline.
        $sneakPayload = $this->storedGroupsPayload($saClient);
        $sneakPayload['groups'][MenuFooterCatalog::GROUP_FOOTER_GUIDANCE][] = $publishedKey;
        $this->submitMenuFooterForm($saClient, $versionOffline, $sneakPayload);
        $this->assertClientStatus($saClient, 422);
        $this->assertClientSelectorTextContains($saClient, '[data-testid="menu-footer-error"]', 'yayında olmadığı için yeni bağlantı olarak eklenemez');
        // Partial writes must not happen: guidance still has no page entry.
        $saClient->request('GET', '/yonetim/bolum/menu-footer');
        $this->assertClientSelectorNotExists($saClient, '[data-testid="menu-footer-group-footer_guidance"] [data-testid="menu-footer-row-'.$publishedKey.'"]');

        // Republishing restores both links at their stored positions.
        $this->changePublication($sa, $published->getId(), true);
        $crawler = $anon->request('GET', '/');
        $this->assertClientSuccessful($anon);
        self::assertSame(
            ['/', $publishedPath, '/dersler'],
            $this->attrs($crawler, 'nav[aria-label="Ana menü"] a'),
        );

        $saClient->request('GET', '/yonetim/bolum/menu-footer');
        $version = $this->currentVersion($saClient);
        $basePayload = $this->storedGroupsPayload($saClient);

        // Duplicate placement in the same group is rejected.
        $dupPayload = $basePayload;
        $dupPayload['groups'][MenuFooterCatalog::GROUP_HEADER][] = $publishedKey;
        $this->submitMenuFooterForm($saClient, $version, $dupPayload);
        $this->assertClientStatus($saClient, 422);
        $this->assertClientSelectorTextContains($saClient, '[data-testid="menu-footer-error"]', 'birden çok kez eklenemez');

        // Unknown page id is rejected without touching the stored layout.
        $unknownPayload = $basePayload;
        $unknownPayload['groups'][MenuFooterCatalog::GROUP_HEADER][] = MenuFooterCatalog::pageKey(new \Symfony\Component\Uid\UuidV7());
        $this->submitMenuFooterForm($saClient, $version, $unknownPayload);
        $this->assertClientStatus($saClient, 422);
        $this->assertClientSelectorTextContains($saClient, '[data-testid="menu-footer-error"]', 'bulunamadı');

        // A known but never-published draft cannot be placed.
        $draftPayload = $basePayload;
        $draftPayload['groups'][MenuFooterCatalog::GROUP_HEADER][] = $draftKey;
        $this->submitMenuFooterForm($saClient, $version, $draftPayload);
        $this->assertClientStatus($saClient, 422);
        $this->assertClientSelectorTextContains($saClient, '[data-testid="menu-footer-error"]', 'yayında olmadığı için yeni bağlantı olarak eklenemez');

        // Page entries are refused in the locked legal group.
        $legalPayload = $basePayload;
        $legalPayload['groups'][MenuFooterCatalog::GROUP_FOOTER_LEGAL][] = $publishedKey;
        $this->submitMenuFooterForm($saClient, $version, $legalPayload);
        $this->assertClientStatus($saClient, 422);
        $this->assertClientSelectorTextContains($saClient, '[data-testid="menu-footer-error"]', 'grubuna sayfa bağlantısı eklenemez');

        // Missing CSRF and an unauthorized role are rejected.
        $saClient->request('POST', '/yonetim/bolum/menu-footer', [
            'expected_version' => (string) $version,
            'groups' => $basePayload['groups'],
            'visibility' => $basePayload['visibility'],
        ]);
        $this->assertClientStatus($saClient, 403);
        $adminClient = $this->browser();
        $this->submitLogin($adminClient, 'menu_link_admin@example.com');
        $adminClient->request('GET', '/yonetim/bolum/menu-footer');
        $this->assertClientStatus($adminClient, 403);
        $adminClient->request('POST', '/yonetim/bolum/menu-footer', ['_token' => 'invalid', 'expected_version' => (string) $version]);
        $this->assertClientStatus($adminClient, 403);

        // A stale form conflicts and never overwrites the live layout.
        $changePayload = $basePayload;
        $changePayload['visibility']['header_catalog'] = '0';
        $this->submitMenuFooterForm($saClient, $version, $changePayload);
        $this->assertClientStatus($saClient, 303);
        $saClient->request('GET', '/yonetim/bolum/menu-footer');
        $afterChange = $this->currentVersion($saClient);
        self::assertSame($version + 1, $afterChange);
        $this->submitMenuFooterForm($saClient, $version, $basePayload);
        $this->assertClientStatus($saClient, 409);
        $saClient->request('GET', '/yonetim/bolum/menu-footer');
        self::assertSame($afterChange, $this->currentVersion($saClient));

        // Restoring defaults removes page placements without touching #250 home sections.
        $this->submitMenuFooterForm($saClient, $afterChange, $this->defaultPayload());
        $this->assertClientStatus($saClient, 303);
        $crawler = $anon->request('GET', '/');
        $this->assertClientSuccessful($anon);
        self::assertSame([], $this->attrs($crawler, 'nav[aria-label="Ana menü"] a[href="'.$publishedPath.'"]'));
        self::assertSame(['/', '/dersler', '/haberler'], $this->attrs($crawler, 'nav[aria-label="Ana menü"] a'));
        $this->assertHomeSectionsRowCount(0);
    }

    /**
     * @return array{groups: array<string, list<string>>, visibility: array<string, string>}
     */
    private function defaultPayload(): array
    {
        $groups = [];
        foreach (MenuFooterCatalog::groups() as $group) {
            $groups[$group->key] = MenuFooterCatalog::defaultKeysForGroup($group->key);
        }
        $visibility = [];
        foreach (MenuFooterCatalog::items() as $item) {
            $visibility[$item->key] = $item->defaultVisible ? '1' : '0';
        }

        return ['groups' => $groups, 'visibility' => $visibility];
    }

    /**
     * @return array{groups: array<string, list<string>>, visibility: array<string, string>}
     */
    private function storedGroupsPayload(KernelBrowser $client): array
    {
        $crawler = $client->getCrawler();
        $groups = [];
        foreach ($crawler->filter('input[name^="groups["]') as $input) {
            \assert($input instanceof \DOMElement);
            $name = (string) $input->getAttribute('name');
            if (1 === preg_match('/^groups\[([a-z_]+)\]\[\]$/', $name, $matches)) {
                $groups[$matches[1]][] = (string) $input->getAttribute('value');
            }
        }
        $visibility = [];
        foreach ($crawler->filter('select[name^="visibility["]') as $select) {
            \assert($select instanceof \DOMElement);
            $name = (string) $select->getAttribute('name');
            if (1 === preg_match('/^visibility\[([^\]]+)\]$/', $name, $matches)) {
                $selected = '1';
                foreach ($select->childNodes as $option) {
                    if ($option instanceof \DOMElement && $option->hasAttribute('selected')) {
                        $selected = (string) $option->getAttribute('value');
                    }
                }
                $visibility[$matches[1]] = $selected;
            }
        }
        foreach ($crawler->filter('input[type="hidden"][name^="visibility["]') as $input) {
            \assert($input instanceof \DOMElement);
            $name = (string) $input->getAttribute('name');
            if (1 === preg_match('/^visibility\[([^\]]+)\]$/', $name, $matches)) {
                $visibility[$matches[1]] = (string) $input->getAttribute('value');
            }
        }

        return ['groups' => $groups, 'visibility' => $visibility];
    }

    /**
     * @param array{groups: array<string, list<string>>, visibility: array<string, string>} $payload
     */
    private function submitMenuFooterForm(KernelBrowser $client, int $expectedVersion, array $payload): void
    {
        $crawler = $client->request('GET', '/yonetim/bolum/menu-footer');
        $token = (string) $crawler->filter('form.admin-menu-footer-form input[name="_token"]')->attr('value');
        $client->request('POST', '/yonetim/bolum/menu-footer', [
            '_token' => $token,
            'expected_version' => (string) $expectedVersion,
            'groups' => $payload['groups'],
            'visibility' => $payload['visibility'],
        ]);
    }

    // The static WebTestCase response/selector assertions follow the most recently created
    // client, so every assertion below pins the exact browser that made the request.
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

    private function assertClientSelectorExists(KernelBrowser $client, string $selector): void
    {
        self::assertGreaterThan(
            0,
            $client->getCrawler()->filter($selector)->count(),
            \sprintf('Selector "%s" not found.', $selector),
        );
    }

    private function assertClientSelectorNotExists(KernelBrowser $client, string $selector): void
    {
        self::assertSame(
            0,
            $client->getCrawler()->filter($selector)->count(),
            \sprintf('Selector "%s" should not exist.', $selector),
        );
    }

    private function currentVersion(KernelBrowser $client): int
    {
        return (int) trim($client->getCrawler()->filter('[data-testid="menu-footer-version"]')->text());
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
            'Yönetim bağlantı zinciri için sentetik sayfa özeti.',
            'Bu sayfa menü ve alt bilgi bağlantı testleri için sentetik içerik taşır.',
        );
        if ($publish) {
            $page = $manager->publish($actor, $page->getId());
        }
        self::ensureKernelShutdown();

        return $page;
    }

    private function changePublication(User $actor, \Symfony\Component\Uid\Uuid $pageId, bool $publish): void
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

    /**
     * @return list<string>
     */
    private function attrs(Crawler $crawler, string $selector): array
    {
        return $crawler->filter($selector)->each(static fn (Crawler $node): string => (string) $node->attr('href'));
    }

    private function assertHomeSectionsRowCount(int $expected): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var HomepageSectionLayoutRepository $repo */
        $repo = static::getContainer()->get(HomepageSectionLayoutRepository::class);
        $row = $repo->findDefault();
        if (0 === $expected) {
            self::assertNull($row);
        } else {
            self::assertNotNull($row);
        }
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
            if ($schema->tablesExist(['site_pages'])) {
                $conn->executeStatement('DELETE FROM site_pages');
            }
            if ($schema->tablesExist(['security_audit_events'])) {
                $conn->executeStatement("DELETE FROM security_audit_events WHERE action IN ('menu_footer_updated', 'site_page_created', 'site_page_published', 'site_page_unpublished')");
            }
            if ($schema->tablesExist(['users'])) {
                $conn->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'menu_link_%@example.com'");
            }
            if ($conn->isConnected()) {
                $conn->close();
            }
            self::ensureKernelShutdown();
        } catch (\Throwable) {
        }
    }
}
