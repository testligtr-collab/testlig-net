<?php

declare(strict_types=1);

namespace App\Tests\Service\Blog;

use App\Entity\BlogPost;
use App\Entity\SecurityAuditEvent;
use App\Entity\User;
use App\Enum\BlogFailureReason;
use App\Enum\BlogPostStatus;
use App\Enum\SecurityAuditAction;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Exception\BlogPostException;
use App\Repository\BlogCategoryRepository;
use App\Repository\BlogPostRepository;
use App\Repository\UserRepository;
use App\Service\Blog\BlogPostManager;
use App\Service\News\NewsArticleManager;
use App\Service\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class BlogPostManagerTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private BlogPostManager $manager;
    private BlogPostRepository $posts;
    private BlogCategoryRepository $categories;

    protected function setUp(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $manager = static::getContainer()->get(BlogPostManager::class);
        $posts = static::getContainer()->get(BlogPostRepository::class);
        $categories = static::getContainer()->get(BlogCategoryRepository::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        self::assertInstanceOf(BlogPostManager::class, $manager);
        self::assertInstanceOf(BlogPostRepository::class, $posts);
        self::assertInstanceOf(BlogCategoryRepository::class, $categories);
        $this->em = $em;
        $this->manager = $manager;
        $this->posts = $posts;
        $this->categories = $categories;
        $this->cleanup();
    }

    protected function tearDown(): void
    {
        $this->cleanup();
        parent::tearDown();
    }

    public function testTwoPersonPublishImmutableSlugOptimisticConflictAndRepublish(): void
    {
        $author = $this->createUser('blog_mgr_author@example.com', UserRole::Admin);
        $editor = $this->createUser('blog_mgr_editor@example.com', UserRole::Admin);
        $publisher = $this->createUser('blog_mgr_publisher@example.com', UserRole::Admin);
        $category = $this->manager->createCategory($author, 'Çalışma Stratejileri');

        // Duplicate createToken must be rejected without writing a second row.
        $token = Uuid::v7()->toRfc4122();
        $post = $this->manager->createDraft(
            $author,
            'İlk Blog Başlığı',
            'Bu kısa özet öğrenciler için ders çalışma planı sunar.',
            'Bu blog yazısı düzenli tekrar ve kısa mola tekniklerini anlatır.',
            $category->getId(),
            $token,
        );
        self::assertSame(BlogPostStatus::Draft, $post->getStatus());
        self::assertSame('ilk-blog-basligi', $post->getSlug());
        self::assertSame(0, $post->getVersion());

        try {
            $this->manager->createDraft(
                $author,
                'Tekrar Gönderilen Taslak',
                'Aynı create_token ile ikinci gönderim.',
                'Bu gönderim mükerrer kayıt olarak reddedilmelidir.',
                $category->getId(),
                $token,
            );
            self::fail('Duplicate create token must raise Conflict.');
        } catch (BlogPostException $e) {
            self::assertSame(BlogFailureReason::Conflict, $e->getReason());
        }

        // Slug conflict gets a deterministic suffix instead of overwriting the first post.
        $second = $this->manager->createDraft(
            $author,
            'İlk Blog Başlığı',
            'Aynı başlıkla ikinci farklı yazı özeti.',
            'İkinci yazının gövdesi farklı tekil slug almalıdır.',
            $category->getId(),
        );
        self::assertNotSame($post->getSlug(), $second->getSlug());
        self::assertStringStartsWith('ilk-blog-basligi-', $second->getSlug());

        // Editor updates draft -> author AND lastContentEditor both blocked from publishing; slug stays unchanged.
        $updated = $this->manager->updateEditorial(
            $editor,
            $post->getId(),
            'Güncellenmiş İlk Blog Başlığı',
            'Güncellenen kısa özet metni burada yer alır.',
            'Güncellenen blog yazısı metni burada detaylı biçimde verilir.',
            $category->getId(),
            0,
            BlogPostStatus::Draft,
        );
        self::assertSame('ilk-blog-basligi', $updated->getSlug());
        self::assertSame(1, $updated->getVersion());

        // Stale form (version 0) is rejected with Conflict and preserves newer data.
        try {
            $this->manager->updateEditorial(
                $publisher,
                $post->getId(),
                'Eski Form Başlığı',
                'Eski form yeni veriyi ezmemelidir.',
                'Eski sürüm numarası ile güncelleme engellenmelidir.',
                $category->getId(),
                0,
                BlogPostStatus::Draft,
            );
            self::fail('Stale version must raise Conflict.');
        } catch (BlogPostException $e) {
            self::assertSame(BlogFailureReason::Conflict, $e->getReason());
        }

        foreach ([$author, $editor] as $blocked) {
            try {
                $this->manager->publish($blocked, $post->getId(), 1, BlogPostStatus::Draft);
                self::fail('Author and last editor must not publish their own blog post.');
            } catch (BlogPostException $e) {
                self::assertSame(BlogFailureReason::SeparationOfDuties, $e->getReason());
            }
        }

        // Third authorized user publishes.
        $published = $this->manager->publish($publisher, $post->getId(), 1, BlogPostStatus::Draft);
        self::assertSame(BlogPostStatus::Published, $published->getStatus());
        self::assertSame(2, $published->getVersion());
        self::assertNotNull($published->getPublishedAt());
        self::assertSame('ilk-blog-basligi', $published->getSlug());

        // Published post cannot be edited directly.
        try {
            $this->manager->updateEditorial(
                $editor,
                $post->getId(),
                'Yayındaki Başlık Değişimi',
                'Yayındayken doğrudan değiştirilemez.',
                'Yayındayken doğrudan güncelleme reddedilmelidir.',
                $category->getId(),
                2,
                BlogPostStatus::Published,
            );
            self::fail('Published post must require unpublish before editing.');
        } catch (BlogPostException $e) {
            self::assertSame(BlogFailureReason::InvalidTransition, $e->getReason());
        }

        // Unpublish closes public visibility; subsequent edit keeps slug immutable and lets another admin republish.
        $unpublished = $this->manager->unpublish($author, $post->getId(), 2, BlogPostStatus::Published);
        self::assertSame(BlogPostStatus::Unpublished, $unpublished->getStatus());
        self::assertSame(3, $unpublished->getVersion());
        self::assertNotNull($unpublished->getUnpublishedAt());
        self::assertNull($this->posts->findPublishedBySlug('ilk-blog-basligi'));

        // After unpublish -> edit by $editor, slug remains immutable and $editor still cannot publish own edit.
        $editedAfterUnpublish = $this->manager->updateEditorial(
            $editor,
            $post->getId(),
            'Tamamen Yeni Başlık Sonradan',
            'Yayından kaldırıldıktan sonra güncellenen özet.',
            'Yayından kaldırıldıktan sonra güncellenen gövde.',
            $category->getId(),
            3,
            BlogPostStatus::Unpublished,
        );
        self::assertSame('ilk-blog-basligi', $editedAfterUnpublish->getSlug());
        self::assertSame(4, $editedAfterUnpublish->getVersion());

        try {
            $this->manager->publish($editor, $post->getId(), 4, BlogPostStatus::Unpublished);
            self::fail('Last editor of unpublished revision must not self-publish.');
        } catch (BlogPostException $e) {
            self::assertSame(BlogFailureReason::SeparationOfDuties, $e->getReason());
        }

        $republished = $this->manager->publish($publisher, $post->getId(), 4, BlogPostStatus::Unpublished);
        self::assertSame(BlogPostStatus::Published, $republished->getStatus());
        self::assertNotNull($this->posts->findPublishedBySlug('ilk-blog-basligi'));
    }

    public function testValidationCrossTypeIsolationAndAuditPrivacy(): void
    {
        $admin = $this->createUser('blog_mgr_val@example.com', UserRole::Admin);
        $teacher = $this->createUser('blog_mgr_teacher@example.com', UserRole::Teacher);
        $suspended = $this->createUser('blog_mgr_susp@example.com', UserRole::Admin);

        // Teacher cannot create category or draft.
        try {
            $this->manager->createCategory($teacher, 'Yetkisiz');
            self::fail('Teacher must not create blog category.');
        } catch (BlogPostException $e) {
            self::assertSame(BlogFailureReason::Unauthorized, $e->getReason());
        }

        // Suspended admin cannot mutate.
        $suspended = $this->em->find(User::class, $suspended->getId());
        self::assertInstanceOf(User::class, $suspended);
        $suspended->transitionTo(UserStatus::Suspended);
        $this->em->flush();
        try {
            $this->manager->createDraft(
                $suspended,
                'Askıdaki Yazar',
                'Askıdaki hesap blog taslağı açamamalıdır.',
                'Askıdaki hesabın taslağı kalıcı olmamalıdır.',
                null,
            );
            self::fail('Suspended admin must not create blog post.');
        } catch (BlogPostException $e) {
            self::assertSame(BlogFailureReason::Unauthorized, $e->getReason());
        }

        // HTML rejection.
        try {
            $this->manager->createDraft(
                $admin,
                'HTML İçerikli Başlık',
                'Normal özet metni burada durur.',
                'Bu gövde <script>alert(1)</script> içerir ve reddedilir.',
                null,
            );
            self::fail('HTML tags must be rejected.');
        } catch (BlogPostException $e) {
            self::assertSame(BlogFailureReason::InvalidInput, $e->getReason());
        }

        // Cross-type isolation: NewsCategory UUID cannot be attached to a BlogPost, and vice versa.
        /** @var NewsArticleManager $news */
        $news = static::getContainer()->get(NewsArticleManager::class);
        $newsCategory = $news->createCategory($admin, 'Haber Kategorisi İzole');

        try {
            $this->manager->createDraft(
                $admin,
                'Yanlış Türde Kategori Testi',
                'Haber kategorisi blog yazısına bağlanamaz.',
                'Tür izolasyonu farklı tablodan UUID geldiğinde reddetmelidir.',
                $newsCategory->getId(),
            );
            self::fail('NewsCategory UUID must not be accepted as a BlogCategory.');
        } catch (BlogPostException $e) {
            self::assertSame(BlogFailureReason::InvalidInput, $e->getReason());
        }

        $blogCategory = $this->manager->createCategory($admin, 'Blog Kategorisi İzole');
        $post = $this->manager->createDraft(
            $admin,
            'Audit Gizlilik Testi Başlık',
            'Kısa özet alanı kesinlikle audit loga yazılmamalı.',
            'CANARY_SECRET_BLOG_BODY_9911 yazı metni audit metadata içinde yer almamalı.',
            $blogCategory->getId(),
        );

        // Publishing without category fails with CategoryRequired.
        $uncat = $this->manager->createDraft(
            $admin,
            'Kategorisiz Yazı',
            'Kategorisi seçilmemiş blog yazısı özeti.',
            'Kategori olmadan yayımlamaya çalışıldığında reddedilir.',
            null,
        );
        $publisher = $this->createUser('blog_mgr_pub2@example.com', UserRole::Admin);
        try {
            $this->manager->publish($publisher, $uncat->getId(), 0, BlogPostStatus::Draft);
            self::fail('Publishing without a blog category must fail.');
        } catch (BlogPostException $e) {
            self::assertSame(BlogFailureReason::CategoryRequired, $e->getReason());
        }

        $this->manager->publish($publisher, $post->getId(), 0, BlogPostStatus::Draft);

        // Audit metadata must contain only safe IDs/status/version — never raw body, summary, or actor email.
        /** @var list<SecurityAuditEvent> $events */
        $events = $this->em->getRepository(SecurityAuditEvent::class)->findAll();
        $blogEvents = array_values(array_filter(
            $events,
            static fn (SecurityAuditEvent $e): bool => \in_array($e->getAction(), [
                SecurityAuditAction::BlogCategoryCreated,
                SecurityAuditAction::BlogPostCreated,
                SecurityAuditAction::BlogPostUpdated,
                SecurityAuditAction::BlogPostPublished,
                SecurityAuditAction::BlogPostUnpublished,
            ], true),
        ));
        self::assertNotEmpty($blogEvents);
        $encoded = json_encode(array_map(static fn (SecurityAuditEvent $e): array => $e->getMetadata(), $blogEvents), \JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('CANARY_SECRET_BLOG_BODY_9911', $encoded);
        self::assertStringNotContainsString('blog_mgr_val@example.com', $encoded);
        self::assertStringNotContainsString('blog_mgr_pub2@example.com', $encoded);
        self::assertStringContainsString('blog_post_id', $encoded);
    }

    public function testDeterministicPublicPaginationAndCategoryFiltering(): void
    {
        $author = $this->createUser('blog_mgr_page_a@example.com', UserRole::Admin);
        $publisher = $this->createUser('blog_mgr_page_b@example.com', UserRole::Admin);
        $catA = $this->manager->createCategory($author, 'Çalışma Teknikleri');
        $catB = $this->manager->createCategory($author, 'Sınav Rehberi');

        for ($i = 1; $i <= 14; ++$i) {
            $cat = $i <= 13 ? $catA : $catB;
            $draft = $this->manager->createDraft(
                $author,
                \sprintf('Sayfalama Blog %02d', $i),
                \sprintf('Sayfalama için kısa özet numarası %02d.', $i),
                \sprintf('Sayfalama doğrulaması için yeterli uzunlukta gövde numarası %02d.', $i),
                $cat->getId(),
            );
            $this->manager->publish($publisher, $draft->getId(), 0, BlogPostStatus::Draft);
        }

        $page1 = $this->posts->listPublicPage(1, 12, null);
        $page2 = $this->posts->listPublicPage(2, 12, null);
        self::assertSame(14, $page1['total']);
        self::assertSame(2, $page1['lastPage']);
        self::assertCount(12, $page1['posts']);
        self::assertCount(2, $page2['posts']);

        // Clamped out-of-range page falls back safely to lastPage.
        $clamped = $this->posts->listPublicPage(99, 12, null);
        self::assertSame(2, $clamped['page']);
        self::assertCount(2, $clamped['posts']);

        $catBPage = $this->posts->listPublicPage(1, 12, $catB);
        self::assertSame(1, $catBPage['total']);
        self::assertCount(1, $catBPage['posts']);
        self::assertSame('Sayfalama Blog 14', $catBPage['posts'][0]->getTitle());
        self::assertCount(2, $this->categories->findWithPublishedPosts());

        $adminCatA = $this->posts->listAdminPage(1, 10, BlogPostStatus::Published, $catA->getId());
        self::assertSame(13, $adminCatA['totalAll']);
        self::assertSame(13, $adminCatA['publishedCount']);
        self::assertSame(13, $adminCatA['filteredTotal']);
        self::assertCount(10, $adminCatA['posts']);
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
            foreach (['blog_posts', 'blog_categories', 'news_articles', 'news_categories'] as $table) {
                if ($schema->tablesExist([$table])) {
                    $conn->executeStatement('DELETE FROM '.$table);
                }
            }
            if ($schema->tablesExist(['security_audit_events'])) {
                $conn->executeStatement("DELETE FROM security_audit_events WHERE action LIKE 'blog\\_%'");
            }
            if ($schema->tablesExist(['users'])) {
                $conn->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'blog_mgr_%@example.com'");
            }
        } catch (\Throwable) {
        }
    }
}
