<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\UserRepository;
use App\Service\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class SiteCmsFlowTest extends WebTestCase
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

    public function testFaqFooterAndFeaturedCardsStayDraftUntilPublished(): void
    {
        $sa = $this->createUser('site_cms_sa@example.com', UserRole::SuperAdmin);
        $admin = $this->createUser('site_cms_admin@example.com', UserRole::Admin);
        $teacher = $this->createUser('site_cms_teacher@example.com', UserRole::Teacher);
        $student = $this->createUser('site_cms_student@example.com', UserRole::Student);

        $anon = $this->browser();
        $empty = $anon->request('GET', '/sss');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertGreaterThan(0, $empty->filter('[data-testid="faq-empty"]')->count());
        self::assertSame(0, $anon->request('GET', '/')->filter('[data-testid="homepage-featured-cms"]')->count());
        self::assertCount(6, $anon->getCrawler()->filter('#vitrin article.hp-vcard'));

        foreach ([$admin, $teacher, $student] as $user) {
            $client = $this->browser();
            $this->login($client, $user->getEmail());
            $client->request('GET', '/yonetim/bolum/sss');
            self::assertResponseStatusCodeSame(403);
            $client->request('GET', '/yonetim/bolum/site-kartlari');
            self::assertResponseStatusCodeSame(403);
        }
        $guest = $this->browser();
        $guest->request('GET', '/yonetim/bolum/sss');
        self::assertResponseRedirects();

        $client = $this->browser();
        $this->login($client, $sa->getEmail());
        $faq = $client->request('GET', '/yonetim/bolum/sss');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');

        $client->request('POST', '/yonetim/bolum/sss', [
            'title' => 'Nasıl kayıt olurum?',
            'body' => 'Kayıt sayfasından hesap açılır.',
            '_token' => 'bad',
        ]);
        self::assertResponseStatusCodeSame(403);

        $this->createItem($client, '/yonetim/bolum/sss', 'Nasıl kayıt olurum?', 'Kayıt sayfasından hesap açılır.', '');
        $this->createItem($client, '/yonetim/bolum/site-kartlari?tur=footer', 'Yardım merkezi', 'Sık kullanılan yardım bağlantısı.', '/iletisim');
        $client->request('POST', '/yonetim/bolum/site-kartlari?tur=featured', [
            'tur' => 'featured',
            'title' => 'Deneme kartı',
            'body' => 'Kısa tanıtım metni burada.',
            'href' => 'javascript:alert(1)',
            '_token' => $this->token($client->request('GET', '/yonetim/bolum/site-kartlari?tur=featured'), 'admin_site_cms_create'),
        ]);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="site-cms-error"]');

        $this->createItem($client, '/yonetim/bolum/site-kartlari?tur=featured', 'Deneme kartı', 'Kısa tanıtım metni burada.', '/dersler');

        $anon = $this->browser();
        self::assertSame(0, $anon->request('GET', '/sss')->filter('[data-testid="faq-item"]')->count());
        self::assertSame(0, $anon->request('GET', '/')->filter('[data-testid="footer-cms-link"]')->count());
        self::assertSame(0, $anon->getCrawler()->filter('[data-testid="homepage-featured-card"]')->count());

        $client = $this->browser();
        $this->login($client, $sa->getEmail());
        $adminPage = $client->request('GET', '/yonetim/bolum/sss');
        $this->publishFirst($client, $adminPage);
        $footerPage = $client->request('GET', '/yonetim/bolum/site-kartlari?tur=footer');
        $this->publishFirst($client, $footerPage);
        $featuredPage = $client->request('GET', '/yonetim/bolum/site-kartlari?tur=featured');
        $this->publishFirst($client, $featuredPage);

        $anon = $this->browser();
        $faqPublic = $anon->request('GET', '/sss');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="faq-item"]', 'Nasıl kayıt olurum?');
        self::assertStringContainsString('Kayıt sayfasından hesap açılır.', (string) $anon->getResponse()->getContent());
        $home = $anon->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertCount(6, $home->filter('#vitrin article.hp-vcard'));
        self::assertSelectorTextContains('[data-testid="footer-cms-link"]', 'Yardım merkezi');
        self::assertSame('/iletisim', $home->filter('[data-testid="footer-cms-link"]')->attr('href'));
        self::assertSelectorTextContains('[data-testid="homepage-featured-card"]', 'Deneme kartı');
        self::assertSame('/dersler', $home->filter('[data-testid="homepage-featured-card"] a')->attr('href'));

        $client = $this->browser();
        $this->login($client, $sa->getEmail());
        $faqAdmin = $client->request('GET', '/yonetim/bolum/sss');
        $unpublish = $faqAdmin->filter('form[action$="/kaldir"]')->first();
        $client->request('POST', (string) $unpublish->attr('action'), [
            '_token' => (string) $unpublish->filter('input[name="_token"]')->attr('value'),
        ]);
        self::assertResponseRedirects('/yonetim/bolum/sss');
        $anon = $this->browser();
        self::assertSame(0, $anon->request('GET', '/sss')->filter('[data-testid="faq-item"]')->count());
    }

    private function createItem(KernelBrowser $client, string $path, string $title, string $body, string $href): void
    {
        $crawler = $client->request('GET', $path);
        self::assertResponseIsSuccessful();
        $payload = [
            'title' => $title,
            'body' => $body,
            '_token' => $this->token($crawler, 'admin_site_cms_create'),
        ];
        if ('' !== $href) {
            $payload['href'] = $href;
        }
        if (str_contains($path, 'tur=footer')) {
            $payload['tur'] = 'footer';
        }
        if (str_contains($path, 'tur=featured')) {
            $payload['tur'] = 'featured';
        }
        $client->request('POST', $path, $payload);
        self::assertResponseRedirects();
        $client->followRedirect();
    }

    private function publishFirst(KernelBrowser $client, Crawler $page): void
    {
        $form = $page->filter('[data-testid="site-cms-publish"]')->first()->ancestors()->filter('form')->first();
        if (0 === $form->count()) {
            $form = $page->filter('form')->reduce(static fn (Crawler $node): bool => str_ends_with((string) $node->attr('action'), '/yayimla'))->first();
        }
        $client->request('POST', (string) $form->attr('action'), [
            '_token' => (string) $form->filter('input[name="_token"]')->attr('value'),
        ]);
        self::assertResponseRedirects();
        $client->followRedirect();
    }

    private function token(Crawler $crawler, string $unused): string
    {
        unset($unused);

        return (string) $crawler->filter('input[name="_token"]')->first()->attr('value');
    }

    private function browser(): KernelBrowser
    {
        self::ensureKernelShutdown();

        return static::createClient();
    }

    private function login(KernelBrowser $client, string $email): void
    {
        $crawler = $client->request('GET', '/giris');
        $client->submit($crawler->selectButton('Giriş yap')->form([
            '_username' => $email,
            '_password' => 'Guclu-Parola-123!',
        ]));
        $client->followRedirect();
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

    private function cleanup(): void
    {
        try {
            self::ensureKernelShutdown();
            self::bootKernel();
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $conn = $em->getConnection();
            $schema = $conn->createSchemaManager();
            if ($schema->tablesExist(['site_cms_items'])) {
                $conn->executeStatement('DELETE FROM site_cms_items');
            }
            if ($schema->tablesExist(['security_audit_events'])) {
                $conn->executeStatement("DELETE FROM security_audit_events WHERE action LIKE 'site_cms_%'");
            }
            if ($schema->tablesExist(['users'])) {
                $conn->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'site_cms_%@example.com'");
            }
            if ($conn->isConnected()) {
                $conn->close();
            }
            self::ensureKernelShutdown();
        } catch (\Throwable) {
        }
    }
}
