<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Entity\User;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\UserRepository;
use App\Service\UserFactory;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

final class AdminHeroSliderFlowTest extends WebTestCase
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
        $saOne = $this->createUser('hero_sa1@example.com', UserRole::SuperAdmin);
        $saTwo = $this->createUser('hero_sa2@example.com', UserRole::SuperAdmin);
        $admin = $this->createUser('hero_admin@example.com', UserRole::Admin);
        $moderator = $this->createUser('hero_mod@example.com', UserRole::Moderator);
        $teacher = $this->createUser('hero_teacher@example.com', UserRole::Teacher);
        $student = $this->createUser('hero_student@example.com', UserRole::Student);
        $unverifiedSa = $this->createUser('hero_unverified_sa@example.com', UserRole::SuperAdmin, verified: false);

        // Step 1: Without any DB record, anonymous GET / preserves the code default hero.
        $anon = $this->browser();
        $crawler = $anon->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('no-store', (string) $anon->getResponse()->headers->get('Cache-Control'));
        self::assertSelectorExists('section.hp-hero');
        self::assertSelectorNotExists('.hp-hero--slides');
        self::assertSelectorTextContains('section.hp-hero h1', 'Öğrenmek için');
        self::assertSelectorExists('section.hp-hero img[src="/images/homepage-preview/hero-world-clean.png"]');
        self::assertSelectorExists('section.hp-hero a[href="/kayit"]');
        self::assertSelectorExists('section.hp-hero a[href="#icerikler"]');
        self::assertSame(0, $crawler->filter('.hp-hero__controls')->count());
        $this->assertHeroRowCount(0);

        // Unauthorized roles (real login) receive 403 on GET, preview GET, save POST, reset POST.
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
                self::assertSelectorNotExists('a[href="/yonetim/bolum/vitrin"]');
            }
            $client->request('GET', '/yonetim/bolum/vitrin');
            self::assertResponseStatusCodeSame(403);
            $client->request('GET', '/yonetim/bolum/vitrin/gorunum');
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', '/yonetim/bolum/vitrin', [
                '_token' => 'invalid',
                'expected_version' => '0',
                'slides' => [$this->slide('Yetkisiz deneme')],
            ]);
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', '/yonetim/bolum/vitrin/sifirla', [
                '_token' => 'invalid',
                'expected_version' => '0',
            ]);
            self::assertResponseStatusCodeSame(403);
        }
        $this->assertHeroRowCount(0);

        // Unverified SuperAdmin cannot use the form login and is rejected even with a session.
        $unverifiedLoginClient = $this->browser();
        $this->submitLogin($unverifiedLoginClient, $unverifiedSa->getEmail());
        $unverifiedLoginClient->request('GET', '/yonetim/bolum/vitrin');
        self::assertResponseRedirects('/giris');

        $unverifiedSessionClient = $this->browser();
        $unverifiedSessionClient->loginUser($unverifiedSa);
        $unverifiedSessionClient->request('GET', '/yonetim/bolum/vitrin');
        self::assertResponseStatusCodeSame(403);
        $unverifiedSessionClient->request('POST', '/yonetim/bolum/vitrin', [
            '_token' => 'invalid',
            'expected_version' => '0',
            'slides' => [$this->slide('Yetkisiz deneme')],
        ]);
        self::assertResponseStatusCodeSame(403);

        // Anonymous is redirected to login for every management route.
        self::getClient($anon);
        $anon->request('GET', '/yonetim/bolum/vitrin');
        self::assertResponseRedirects('/giris');
        $anon->request('GET', '/yonetim/bolum/vitrin/gorunum');
        self::assertResponseRedirects('/giris');
        $anon->request('POST', '/yonetim/bolum/vitrin', ['slides' => [$this->slide('Anonim deneme')]]);
        self::assertResponseRedirects('/giris');
        $anon->request('POST', '/yonetim/bolum/vitrin/sifirla');
        self::assertResponseRedirects('/giris');
        $this->assertHeroRowCount(0);

        // Step 2: SuperAdmin opens the screen; GET is read-only and shows defaults state.
        $saOneClient = $this->browser();
        $this->submitLogin($saOneClient, $saOne->getEmail());
        $saOneClient->request('GET', '/yonetim');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#panel-sidebar a[href="/yonetim/bolum/vitrin"]');

        $saOneCrawler = $saOneClient->request('GET', '/yonetim/bolum/vitrin');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('[data-testid="hero-slider-layout-state"]', 'Kod varsayılanı etkin');
        self::assertSelectorTextSame('[data-testid="hero-slider-version"]', '0');
        $this->assertHeroRowCount(0);

        $saOneClient->request('GET', '/yonetim/bolum/vitrin/gorunum');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('[data-testid="preview-hero"]', 'Öğrenmek için');
        $this->assertHeroRowCount(0);

        $saOneCsrf = (string) $saOneCrawler->filter('form.admin-hero-slider-form input[name="_token"]')->attr('value');
        self::assertNotSame('', $saOneCsrf);

        // Missing or invalid CSRF is rejected with 403 and writes nothing.
        $saOneClient->request('POST', '/yonetim/bolum/vitrin', [
            'expected_version' => '0',
            'slides' => [$this->slide('CSRF siz deneme')],
        ]);
        self::assertResponseStatusCodeSame(403);
        $saOneClient->request('POST', '/yonetim/bolum/vitrin', [
            '_token' => 'invalid-token',
            'expected_version' => '0',
            'slides' => [$this->slide('CSRF siz deneme')],
        ]);
        self::assertResponseStatusCodeSame(403);
        $this->assertHeroRowCount(0);

        // Server validations return 422 with zero partial writes and no visitor change.
        $invalidPayloads = [
            'empty_showcase' => [],
            'too_many_slides' => [$this->slide('Bir'), $this->slide('İki'), $this->slide('Üç'), $this->slide('Dört')],
            'unknown_image' => [$this->slide('Başlık', image: 'https://example.com/x.png')],
            'unknown_target' => [$this->slide('Başlık', target: 'https://example.com')],
            'empty_title' => [$this->slide('   ')],
            'html_title' => [$this->slide('<b>Kalın</b> başlık')],
            'overlong_title' => [$this->slide(str_repeat('a', 91))],
            'overlong_lead' => [$this->slide('Başlık', lead: str_repeat('b', 201))],
            'label_without_target' => [$this->slide('Başlık', target: '', label: 'Etiket')],
            'overlong_label' => [$this->slide('Başlık', label: str_repeat('c', 41))],
        ];
        foreach ($invalidPayloads as $case => $slides) {
            self::getClient($saOneClient);
            $saOneClient->request('POST', '/yonetim/bolum/vitrin', [
                '_token' => $saOneCsrf,
                'expected_version' => '0',
                'slides' => $slides,
            ]);
            self::assertResponseStatusCodeSame(422, 'case: '.$case);
            $this->assertHeroRowCount(0);
        }
        $saOneClient->request('POST', '/yonetim/bolum/vitrin', [
            '_token' => $saOneCsrf,
            'expected_version' => '0',
        ]);
        self::assertResponseStatusCodeSame(422);
        $this->assertHeroRowCount(0);

        self::getClient($anon);
        $anon->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.hp-hero--slides');
        self::assertSelectorTextContains('section.hp-hero h1', 'Öğrenmek için');

        // Step 3: Two SuperAdmins hold the version-0 form; the first save wins, the stale one gets 409.
        $saTwoClient = $this->browser();
        $this->submitLogin($saTwoClient, $saTwo->getEmail());
        $saTwoCrawler = $saTwoClient->request('GET', '/yonetim/bolum/vitrin');
        self::assertResponseIsSuccessful();
        $saTwoCsrf = (string) $saTwoCrawler->filter('form.admin-hero-slider-form input[name="_token"]')->attr('value');

        $slidesV1 = [
            $this->slide('Birinci vitrin başlığı', 'Birinci açıklama metni.', 'hero-students', 'register', null),
            $this->slide('İkinci vitrin başlığı', 'İkinci açıklama metni.', 'hero-world-clean', 'anchor-icerikler', 'İçeriğe göz at'),
        ];
        self::getClient($saOneClient);
        $saOneClient->request('POST', '/yonetim/bolum/vitrin', [
            '_token' => $saOneCsrf,
            'expected_version' => '0',
            'slides' => $slidesV1,
        ]);
        self::assertResponseStatusCodeSame(303);
        $this->assertHeroRowCount(1);
        $this->assertAuditCount(1);

        self::getClient($saTwoClient);
        $saTwoClient->request('POST', '/yonetim/bolum/vitrin', [
            '_token' => $saTwoCsrf,
            'expected_version' => '0',
            'slides' => [$this->slide('Eski form başlığı')],
        ]);
        self::assertResponseStatusCodeSame(409);
        $this->assertAuditCount(1);

        // Anonymous visitor sees the saved slider on the next request; first slide is server-rendered.
        self::getClient($anon);
        $anonCrawler = $anon->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('no-store', (string) $anon->getResponse()->headers->get('Cache-Control'));
        self::assertSame(1, $anonCrawler->filter('h1')->count());
        $slides = $anonCrawler->filter('.hp-hero--slides .hp-hero__slide');
        self::assertCount(2, $slides);
        self::assertStringContainsString('Birinci vitrin başlığı', (string) $slides->eq(0)->text());
        self::assertNull($slides->eq(0)->attr('hidden'));
        self::assertNotNull($slides->eq(1)->attr('hidden'));
        self::assertStringContainsString('İkinci vitrin başlığı', (string) $slides->eq(1)->text());
        self::assertSame('/kayit', $slides->eq(0)->filter('a')->attr('href'));
        self::assertSame('Ücretsiz Başla', trim((string) $slides->eq(0)->filter('a')->text()));
        self::assertSame('#icerikler', $slides->eq(1)->filter('a')->attr('href'));
        self::assertSame('İçeriğe göz at', trim((string) $slides->eq(1)->filter('a')->text()));
        self::assertSame('/images/homepage-preview/hero-students.png', $slides->eq(0)->filter('img')->attr('src'));
        self::assertSame('lazy', $slides->eq(1)->filter('img')->attr('loading'));
        self::assertCount(1, $anonCrawler->filter('.hp-hero__controls'));
        self::assertCount(2, $anonCrawler->filter('.hp-hero__dot'));
        self::assertSelectorTextSame('.hp-hero__position', 'Slayt 1 / 2');

        // Step 4: Reordering applies to the next anonymous request.
        self::getClient($saOneClient);
        $saOneCrawler = $saOneClient->request('GET', '/yonetim/bolum/vitrin');
        $saOneCsrf = (string) $saOneCrawler->filter('form.admin-hero-slider-form input[name="_token"]')->attr('value');
        self::assertSelectorTextSame('[data-testid="hero-slider-version"]', '1');
        self::assertSelectorTextContains('[data-testid="hero-slider-layout-state"]', 'Özel vitrin etkin');

        $saOneClient->request('POST', '/yonetim/bolum/vitrin', [
            '_token' => $saOneCsrf,
            'expected_version' => '1',
            'slides' => [$slidesV1[1], $slidesV1[0]],
        ]);
        self::assertResponseStatusCodeSame(303);

        self::getClient($anon);
        $anonCrawler = $anon->request('GET', '/');
        $slides = $anonCrawler->filter('.hp-hero--slides .hp-hero__slide');
        self::assertStringContainsString('İkinci vitrin başlığı', (string) $slides->eq(0)->text());
        self::assertStringContainsString('Birinci vitrin başlığı', (string) $slides->eq(1)->text());

        // Saving the identical layout again is a no-op: version stays at 2.
        self::getClient($saOneClient);
        $saOneClient->request('POST', '/yonetim/bolum/vitrin', [
            '_token' => $saOneCsrf,
            'expected_version' => '2',
            'slides' => [$slidesV1[1], $slidesV1[0]],
        ]);
        self::assertResponseStatusCodeSame(303);
        $saOneCrawler = $saOneClient->request('GET', '/yonetim/bolum/vitrin');
        self::assertSelectorTextSame('[data-testid="hero-slider-version"]', '2');
        $saOneCsrf = (string) $saOneCrawler->filter('form.admin-hero-slider-form input[name="_token"]')->attr('value');

        // Step 5: A single slide renders without carousel controls.
        self::getClient($saOneClient);
        $saOneClient->request('POST', '/yonetim/bolum/vitrin', [
            '_token' => $saOneCsrf,
            'expected_version' => '2',
            'slides' => [
                $this->slide('Tek slaytlık duyuru', 'Kontroller gizlenir.', 'hero-world', 'catalog', null),
            ],
        ]);
        self::assertResponseStatusCodeSame(303);

        self::getClient($anon);
        $anonCrawler = $anon->request('GET', '/');
        self::assertCount(1, $anonCrawler->filter('.hp-hero--slides .hp-hero__slide'));
        self::assertSame(0, $anonCrawler->filter('.hp-hero__controls')->count());
        self::assertSelectorTextContains('.hp-hero--slides h1', 'Tek slaytlık duyuru');
        self::assertSame('/dersler', $anonCrawler->filter('.hp-hero--slides a')->attr('href'));

        // Step 6: A button targeting a hideable homepage section is suppressed while hidden.
        self::getClient($saOneClient);
        $saOneClient->request('POST', '/yonetim/bolum/vitrin', [
            '_token' => $saOneCsrf,
            'expected_version' => '3',
            'slides' => [
                $this->slide('Sınıf çapalı slayt', '', 'hero-world-clean', 'anchor-siniflar', null),
            ],
        ]);
        self::assertResponseStatusCodeSame(303);
        self::getClient($anon);
        $anonCrawler = $anon->request('GET', '/');
        self::assertSame('#siniflar', $anonCrawler->filter('.hp-hero--slides a')->attr('href'));

        $this->saveHomepageSections($saOneClient, hide: ['siniflar']);
        self::getClient($anon);
        $anonCrawler = $anon->request('GET', '/');
        self::assertSelectorTextContains('.hp-hero--slides h1', 'Sınıf çapalı slayt');
        self::assertSame(0, $anonCrawler->filter('.hp-hero--slides a[href="#siniflar"]')->count());
        self::assertSame(0, $anonCrawler->filter('#siniflar')->count());

        $this->saveHomepageSections($saOneClient, hide: []);
        self::getClient($anon);
        $anonCrawler = $anon->request('GET', '/');
        self::assertSame('#siniflar', $anonCrawler->filter('.hp-hero--slides a')->attr('href'));

        // Step 7: Reset requires CSRF and the current version; then the default hero returns.
        self::getClient($saOneClient);
        $saOneCrawler = $saOneClient->request('GET', '/yonetim/bolum/vitrin');
        self::assertSelectorTextSame('[data-testid="hero-slider-version"]', '4');
        $resetCsrf = (string) $saOneCrawler->filter('form[action="/yonetim/bolum/vitrin/sifirla"] input[name="_token"]')->attr('value');
        self::assertNotSame('', $resetCsrf);

        $saOneClient->request('POST', '/yonetim/bolum/vitrin/sifirla', [
            '_token' => 'invalid-token',
            'expected_version' => '4',
        ]);
        self::assertResponseStatusCodeSame(403);
        $this->assertHeroRowCount(1);

        $saOneClient->request('POST', '/yonetim/bolum/vitrin/sifirla', [
            '_token' => $resetCsrf,
            'expected_version' => '1',
        ]);
        self::assertResponseStatusCodeSame(409);
        $this->assertHeroRowCount(1);

        $saOneClient->request('POST', '/yonetim/bolum/vitrin/sifirla', [
            '_token' => $resetCsrf,
            'expected_version' => '4',
        ]);
        self::assertResponseStatusCodeSame(303);
        $this->assertHeroRowCount(0);
        $this->assertAuditCount(5);
        $this->assertLastAuditIsReset();

        // Homepage section layout written in step 6 survives the hero reset untouched.
        $this->assertHomepageSectionRowCount(1);

        self::getClient($anon);
        $anonCrawler = $anon->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.hp-hero--slides');
        self::assertSelectorTextContains('section.hp-hero h1', 'Öğrenmek için');
        self::assertSelectorExists('section.hp-hero a[href="/kayit"]');
        self::assertSelectorExists('section.hp-hero a[href="#icerikler"]');
        self::assertSelectorExists('#siniflar');

        // The management screen is back to the code-default state.
        self::getClient($saOneClient);
        $saOneCrawler = $saOneClient->request('GET', '/yonetim/bolum/vitrin');
        self::assertSelectorTextContains('[data-testid="hero-slider-layout-state"]', 'Kod varsayılanı etkin');
        self::assertSelectorTextSame('[data-testid="hero-slider-version"]', '0');
    }

    public function testCorruptStoredConfigFallsBackToDefaultHeroWithout500(): void
    {
        $sa = $this->createUser('hero_corrupt_sa@example.com', UserRole::SuperAdmin);

        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->getConnection()->executeStatement(
            'INSERT INTO hero_slide_layouts (id, layout_key, slides_config, version, updated_by_id, created_at, updated_at)
             VALUES (:id, :k, :cfg, 7, NULL, :now, :now)',
            [
                'id' => Uuid::v7()->toBinary(),
                'k' => 'default',
                'cfg' => json_encode([
                    ['title' => 'Bozuk', 'lead' => '', 'image' => 'https://example.com/x.png', 'button_target' => null, 'button_label' => null],
                ], \JSON_THROW_ON_ERROR),
                'now' => new \DateTimeImmutable('2026-12-03 08:00:00'),
            ],
            [
                'id' => ParameterType::BINARY,
                'now' => Types::DATETIME_IMMUTABLE,
            ],
        );
        self::ensureKernelShutdown();

        $anon = $this->browser();
        $anon->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.hp-hero--slides');
        self::assertSelectorTextContains('section.hp-hero h1', 'Öğrenmek için');

        $client = $this->browser();
        $this->submitLogin($client, $sa->getEmail());
        $client->request('GET', '/yonetim/bolum/vitrin');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="hero-slider-layout-state"]', 'Kod varsayılanı etkin');
        self::assertSelectorTextSame('[data-testid="hero-slider-version"]', '7');
    }

    /**
     * @return array{title: string, lead: string, image: string, button_target: string, button_label: string}
     */
    private function slide(
        string $title,
        string $lead = '',
        string $image = 'hero-world-clean',
        string $target = 'register',
        ?string $label = null,
    ): array {
        return [
            'title' => $title,
            'lead' => $lead,
            'image' => $image,
            'button_target' => $target,
            'button_label' => $label ?? '',
        ];
    }

    /**
     * @param list<string> $hide
     */
    private function saveHomepageSections(KernelBrowser $client, array $hide): void
    {
        self::getClient($client);
        $crawler = $client->request('GET', '/yonetim/bolum/ana-sayfa');
        self::assertResponseIsSuccessful();
        $csrf = (string) $crawler->filter('form.admin-home-sections-form input[name="_token"]')->attr('value');
        $version = (string) $crawler->filter('form.admin-home-sections-form input[name="expected_version"]')->attr('value');

        $keys = ['hero', 'siniflar', 'seviyeler', 'vitrin', 'icerikler', 'ogretmenler', 'kurumlar', 'her-ekran', 'haberler', 'closing'];
        $visibility = [];
        foreach ($keys as $key) {
            $visibility[$key] = \in_array($key, $hide, true) ? '0' : '1';
        }

        $client->request('POST', '/yonetim/bolum/ana-sayfa', [
            '_token' => $csrf,
            'expected_version' => $version,
            'order' => $keys,
            'visibility' => $visibility,
        ]);
        self::assertResponseStatusCodeSame(303);
    }

    private function assertHeroRowCount(int $expected): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $count = (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM hero_slide_layouts');
        self::assertSame($expected, $count);
        self::ensureKernelShutdown();
    }

    private function assertHomepageSectionRowCount(int $expected): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $count = (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM homepage_section_layouts');
        self::assertSame($expected, $count);
        self::ensureKernelShutdown();
    }

    private function assertAuditCount(int $expected): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $count = (int) $em->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM security_audit_events WHERE action = 'hero_slides_updated'",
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
            "SELECT metadata FROM security_audit_events WHERE action = 'hero_slides_updated'",
        );
        $resetAudits = 0;
        foreach ($rows as $metadata) {
            self::assertIsString($metadata);
            $decoded = json_decode($metadata, true);
            self::assertIsArray($decoded);
            self::assertSame('hero_slide_layout', $decoded['resource_type'] ?? null);
            // Raw slide text must never reach the audit log.
            self::assertArrayNotHasKey('title', $decoded);
            self::assertArrayNotHasKey('lead', $decoded);
            if (true === ($decoded['reset_to_default'] ?? false)) {
                ++$resetAudits;
                self::assertSame(0, $decoded['slide_count'] ?? null);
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
            if ($schema->tablesExist(['hero_slide_layouts'])) {
                $conn->executeStatement('DELETE FROM hero_slide_layouts');
            }
            if ($schema->tablesExist(['homepage_section_layouts'])) {
                $conn->executeStatement('DELETE FROM homepage_section_layouts');
            }
            if ($schema->tablesExist(['security_audit_events'])) {
                $conn->executeStatement("DELETE FROM security_audit_events WHERE action IN ('hero_slides_updated', 'homepage_sections_updated')");
            }
            if ($schema->tablesExist(['users'])) {
                $conn->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'hero_%@example.com'");
            }
            if ($conn->isConnected()) {
                $conn->close();
            }
            self::ensureKernelShutdown();
        } catch (\Throwable) {
        }
    }
}
