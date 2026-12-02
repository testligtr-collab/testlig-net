<?php

declare(strict_types=1);

namespace App\Tests\Service\SitePage;

use App\Entity\SecurityAuditEvent;
use App\Entity\SitePage;
use App\Entity\User;
use App\Enum\SecurityAuditAction;
use App\Enum\SitePageFailureReason;
use App\Enum\SitePageStatus;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Exception\SitePageException;
use App\Repository\SitePageRepository;
use App\Repository\UserRepository;
use App\Service\SitePage\SitePageManager;
use App\Service\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class SitePageManagerTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private SitePageManager $manager;
    private SitePageRepository $pages;

    protected function setUp(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $manager = static::getContainer()->get(SitePageManager::class);
        $pages = static::getContainer()->get(SitePageRepository::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        self::assertInstanceOf(SitePageManager::class, $manager);
        self::assertInstanceOf(SitePageRepository::class, $pages);
        $this->em = $em;
        $this->manager = $manager;
        $this->pages = $pages;
        $this->cleanup();
    }

    protected function tearDown(): void
    {
        $this->cleanup();
        parent::tearDown();
    }

    public function testSlugLifecycleOptimisticConflictAndRepublish(): void
    {
        $sa = $this->createUser('page_mgr_sa@example.com', UserRole::SuperAdmin);

        // Duplicate createToken must be rejected without writing a second row.
        $token = Uuid::v7()->toRfc4122();
        $page = $this->manager->createDraft(
            $sa,
            'HakZiyaret Sayfası',
            'hak-ziyaret',
            'Bu kısa özet sentetik sayfa içeriğini tanıtır.',
            'Bu sayfa gövdesi sentetik bilgilendirme metni içerir.',
            $token,
        );
        self::assertSame(SitePageStatus::Draft, $page->getStatus());
        self::assertSame('hak-ziyaret', $page->getSlug());
        self::assertSame(0, $page->getVersion());
        self::assertFalse($page->slugLocked());

        try {
            $this->manager->createDraft(
                $sa,
                'Tekrar Gönderilen Taslak',
                'tekrar-taslak',
                'Aynı create_token ile ikinci gönderim.',
                'Bu gönderim mükerrer kayıt olarak reddedilmelidir.',
                $token,
            );
            self::fail('Duplicate create token must raise Conflict.');
        } catch (SitePageException $e) {
            self::assertSame(SitePageFailureReason::Conflict, $e->getReason());
        }

        // Explicit slug conflict is rejected instead of being silently renamed.
        try {
            $this->manager->createDraft(
                $sa,
                'Çakışan Adres',
                'hak-ziyaret',
                'Aynı adres ikinci sayfaya verilemez.',
                'Çakışan adres açık bir hata ile reddedilmelidir.',
            );
            self::fail('Taken explicit slug must raise InvalidInput.');
        } catch (SitePageException $e) {
            self::assertSame(SitePageFailureReason::InvalidInput, $e->getReason());
            self::assertStringContainsString('başka bir sayfada kullanılıyor', $e->getMessage());
        }

        // Empty slug is generated from the title; a second generated slug gets a suffix.
        $generated = $this->manager->createDraft(
            $sa,
            'Otomatik Adresli Sayfa',
            '',
            'Adresi başlıktan üretilen sayfa özeti.',
            'Adres üretimi başlık transliterasyonu ile yapılır.',
        );
        self::assertSame('otomatik-adresli-sayfa', $generated->getSlug());
        $generatedTwo = $this->manager->createDraft(
            $sa,
            'Otomatik Adresli Sayfa',
            '',
            'Aynı başlıklı ikinci sayfanın özeti.',
            'Üretilen adres çakışırsa son ek alır, sessiz ezme olmaz.',
        );
        self::assertSame('otomatik-adresli-sayfa-2', $generatedTwo->getSlug());

        // Before the first publish the slug may still change.
        $renamed = $this->manager->update(
            $sa,
            $page->getId(),
            'HakZiyaret Sayfası Güncel',
            'yeni-adres',
            'Güncellenen kısa özet metni burada yer alır.',
            'Güncellenen sayfa metni burada detaylı biçimde verilir.',
            0,
            SitePageStatus::Draft,
        );
        self::assertSame('yeni-adres', $renamed->getSlug());
        self::assertSame(1, $renamed->getVersion());

        // Stale form (version 0) is rejected with Conflict and preserves newer data.
        try {
            $this->manager->update(
                $sa,
                $page->getId(),
                'Eski Form Başlığı',
                'yeni-adres',
                'Eski form yeni veriyi ezmemelidir.',
                'Eski sürüm numarası ile güncelleme engellenmelidir.',
                0,
                SitePageStatus::Draft,
            );
            self::fail('Stale version must raise Conflict.');
        } catch (SitePageException $e) {
            self::assertSame(SitePageFailureReason::Conflict, $e->getReason());
        }

        // A wrong-status transition is rejected.
        try {
            $this->manager->unpublish($sa, $page->getId(), 1, SitePageStatus::Draft);
            self::fail('Unpublishing a draft must raise InvalidTransition.');
        } catch (SitePageException $e) {
            self::assertSame(SitePageFailureReason::InvalidTransition, $e->getReason());
        }

        $published = $this->manager->publish($sa, $page->getId(), 1, SitePageStatus::Draft);
        self::assertSame(SitePageStatus::Published, $published->getStatus());
        self::assertSame(2, $published->getVersion());
        self::assertNotNull($published->getPublishedAt());
        self::assertTrue($published->slugLocked());
        self::assertNotNull($this->pages->findPublishedBySlug('yeni-adres'));

        // Published page cannot be edited in place (V1 has no draft revision store).
        try {
            $this->manager->update(
                $sa,
                $page->getId(),
                'Yayındaki Başlık Değişimi',
                'yeni-adres',
                'Yayındayken doğrudan değiştirilemez.',
                'Yayındayken doğrudan güncelleme reddedilmelidir.',
                2,
                SitePageStatus::Published,
            );
            self::fail('Published page must require unpublish before editing.');
        } catch (SitePageException $e) {
            self::assertSame(SitePageFailureReason::InvalidTransition, $e->getReason());
        }

        $unpublished = $this->manager->unpublish($sa, $page->getId(), 2, SitePageStatus::Published);
        self::assertSame(SitePageStatus::Unpublished, $unpublished->getStatus());
        self::assertSame(3, $unpublished->getVersion());
        self::assertNotNull($unpublished->getUnpublishedAt());
        self::assertNull($this->pages->findPublishedBySlug('yeni-adres'));

        // After the first publish the slug stays locked even while unpublished.
        try {
            $this->manager->update(
                $sa,
                $page->getId(),
                'Adres Değiştirme Denemesi',
                'baska-adres',
                'İlk yayımdan sonra adres değişemez.',
                'Adres kilidi kaldırılmış durumda da korunmalıdır.',
                3,
                SitePageStatus::Unpublished,
            );
            self::fail('Slug change after first publish must raise InvalidTransition.');
        } catch (SitePageException $e) {
            self::assertSame(SitePageFailureReason::InvalidTransition, $e->getReason());
        }

        // Title may change; the URL stays the same, and republication reuses it.
        $edited = $this->manager->update(
            $sa,
            $page->getId(),
            'Tamamen Yeni Başlık',
            'yeni-adres',
            'Yayından kaldırıldıktan sonra güncellenen özet.',
            'Yayından kaldırıldıktan sonra güncellenen gövde.',
            3,
            SitePageStatus::Unpublished,
        );
        self::assertSame('yeni-adres', $edited->getSlug());

        $republished = $this->manager->publish($sa, $page->getId(), 4, SitePageStatus::Unpublished);
        self::assertSame(SitePageStatus::Published, $republished->getStatus());
        self::assertNotNull($this->pages->findPublishedBySlug('yeni-adres'));
    }

    public function testAuthorizationValidationAndAuditPrivacy(): void
    {
        $sa = $this->createUser('page_mgr_sa2@example.com', UserRole::SuperAdmin);
        $admin = $this->createUser('page_mgr_admin@example.com', UserRole::Admin);
        $moderator = $this->createUser('page_mgr_mod@example.com', UserRole::Moderator);
        $teacher = $this->createUser('page_mgr_teacher@example.com', UserRole::Teacher);

        foreach ([$admin, $moderator, $teacher] as $denied) {
            try {
                $this->manager->createDraft(
                    $denied,
                    'Yetkisiz Sayfa',
                    'yetkisiz-sayfa',
                    'Yetkisiz rol sayfa oluşturamaz.',
                    'Yalnız Süper Yönetici sayfa oluşturabilmelidir.',
                );
                self::fail('Non-SuperAdmin must not create site pages.');
            } catch (SitePageException $e) {
                self::assertSame(SitePageFailureReason::Unauthorized, $e->getReason());
            }
        }

        // Suspended SuperAdmin loses the gate because the actor is reloaded fresh.
        $suspended = $this->em->find(User::class, $sa->getId());
        self::assertInstanceOf(User::class, $suspended);
        $suspended->transitionTo(UserStatus::Suspended);
        $this->em->flush();
        try {
            $this->manager->createDraft(
                $suspended,
                'Askıdaki Hesap Sayfası',
                'askida-sayfa',
                'Askıdaki hesap sayfa açamamalıdır.',
                'Askıdaki hesabın taslağı kalıcı olmamalıdır.',
            );
            self::fail('Suspended SuperAdmin must not create site pages.');
        } catch (SitePageException $e) {
            self::assertSame(SitePageFailureReason::Unauthorized, $e->getReason());
        }
        $restored = $this->em->find(User::class, $sa->getId());
        self::assertInstanceOf(User::class, $restored);
        $restored->transitionTo(UserStatus::Active);
        $this->em->flush();

        // HTML, reserved slug, malformed slug and overlong fields are rejected.
        foreach ([
            ['HTML Başlık', 'html-sayfa', 'Normal özet metni burada durur.', 'Bu gövde <script>alert(1)</script> içerir.'],
            ['Yasal Gölge', 'gizlilik', 'Yasal adres gölgelenemez özeti.', 'Yasal sayfa adresi ayrılmıştır ve kullanılamaz.'],
            ['Bozuk Adres', 'Bozuk Adres!', 'Bozuk adres özeti burada durur.', 'Adres biçimi geçersiz olduğu için reddedilir.'],
            ['Kısa Özet', 'kisa-ozet', 'kısa', 'Gövde metni yeterli uzunlukta yazılmıştır burada.'],
        ] as [$title, $slug, $summary, $body]) {
            try {
                $this->manager->createDraft($sa, $title, $slug, $summary, $body);
                self::fail('Invalid input must be rejected: '.$slug);
            } catch (SitePageException $e) {
                self::assertSame(SitePageFailureReason::InvalidInput, $e->getReason());
            }
        }

        $page = $this->manager->createDraft(
            $sa,
            'Audit Gizlilik Testi Başlık',
            'audit-gizlilik',
            'Kısa özet alanı kesinlikle audit loga yazılmamalı.',
            'CANARY_SECRET_PAGE_BODY_9911 sayfa metni audit metadata içinde yer almamalı.',
        );
        $this->manager->publish($sa, $page->getId(), 0, SitePageStatus::Draft);

        /** @var list<SecurityAuditEvent> $events */
        $events = $this->em->getRepository(SecurityAuditEvent::class)->findAll();
        $pageEvents = array_values(array_filter(
            $events,
            static fn (SecurityAuditEvent $e): bool => \in_array($e->getAction(), [
                SecurityAuditAction::SitePageCreated,
                SecurityAuditAction::SitePagePublished,
            ], true),
        ));
        self::assertNotEmpty($pageEvents);
        $encoded = json_encode(array_map(static fn (SecurityAuditEvent $e): array => $e->getMetadata(), $pageEvents), \JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('CANARY_SECRET_PAGE_BODY_9911', $encoded);
        self::assertStringNotContainsString('page_mgr_sa2@example.com', $encoded);
        self::assertStringNotContainsString('Audit Gizlilik Testi Başlık', $encoded);
        self::assertStringContainsString('site_page_id', $encoded);
    }

    public function testDeterministicAdminPaginationAndPublishedQueries(): void
    {
        $sa = $this->createUser('page_mgr_page_sa@example.com', UserRole::SuperAdmin);

        $ids = [];
        for ($i = 1; $i <= 16; ++$i) {
            $draft = $this->manager->createDraft(
                $sa,
                \sprintf('Sayfalama Sayfası %02d', $i),
                \sprintf('sayfalama-%02d', $i),
                \sprintf('Sayfalama için kısa özet numarası %02d.', $i),
                \sprintf('Sayfalama doğrulaması için yeterli uzunlukta gövde numarası %02d.', $i),
            );
            $ids[] = $draft->getId()->toRfc4122();
        }

        $page1 = $this->pages->listAdminPage(1, 15, null);
        $page2 = $this->pages->listAdminPage(2, 15, null);
        self::assertSame(16, $page1['totalAll']);
        self::assertSame(16, $page1['draftCount']);
        self::assertSame(2, $page1['lastPage']);
        self::assertCount(15, $page1['pages']);
        self::assertCount(1, $page2['pages']);
        $seen = array_map(static fn (SitePage $p): string => $p->getId()->toRfc4122(), [...$page1['pages'], ...$page2['pages']]);
        self::assertSame($ids, array_values(array_intersect($ids, $seen)));
        self::assertCount(16, array_unique($seen));

        // Clamped out-of-range page falls back safely to lastPage.
        $clamped = $this->pages->listAdminPage(99, 15, null);
        self::assertSame(2, $clamped['page']);

        $last = $this->pages->findOneBySlug('sayfalama-16');
        self::assertInstanceOf(SitePage::class, $last);
        $this->manager->publish($sa, $last->getId(), 0, SitePageStatus::Draft);

        $publishedOnly = $this->pages->listAdminPage(1, 15, SitePageStatus::Published);
        self::assertSame(1, $publishedOnly['filteredTotal']);
        self::assertSame(1, $publishedOnly['publishedCount']);
        self::assertSame(15, $publishedOnly['draftCount']);

        $sitemap = $this->pages->findPublishedSitemapEntries();
        self::assertCount(1, $sitemap);
        self::assertSame('sayfalama-16', $sitemap[0]->getSlug());
        self::assertNull($this->pages->findPublishedBySlug('sayfalama-15'));
    }

    private function createUser(string $email, UserRole $role): User
    {
        /** @var UserFactory $factory */
        $factory = static::getContainer()->get(UserFactory::class);
        $initial = $role->isPrivilegedBootstrapRole() ? UserRole::Teacher : $role;
        $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', 'Ad', 'Min', $initial);
        $user->markEmailVerified(new \DateTimeImmutable('2026-01-01 00:00:00'));
        $user->transitionTo(UserStatus::Active);
        if ($initial !== $role) {
            $user->addGlobalRole($role);
        }
        /** @var UserRepository $users */
        $users = static::getContainer()->get(UserRepository::class);
        $users->save($user);

        return $user;
    }

    private function cleanup(): void
    {
        try {
            $conn = $this->em->getConnection();
            $schema = $conn->createSchemaManager();
            if ($schema->tablesExist(['site_pages'])) {
                $conn->executeStatement('DELETE FROM site_pages');
            }
            if ($schema->tablesExist(['security_audit_events'])) {
                $conn->executeStatement("DELETE FROM security_audit_events WHERE action LIKE 'site_page\\_%'");
            }
            if ($schema->tablesExist(['users'])) {
                $conn->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'page_mgr_%@example.com'");
            }
        } catch (\Throwable) {
        }
    }
}
