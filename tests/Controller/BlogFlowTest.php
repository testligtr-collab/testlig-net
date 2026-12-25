<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\UserRepository;
use App\Service\News\NewsArticleManager;
use App\Service\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class BlogFlowTest extends WebTestCase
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

    public function testAuthorizationEmptyStateAndNavIsolation(): void
    {
        $anon = $this->browser();
        $anon->request('GET', '/yonetim/blog');
        self::assertResponseRedirects('/giris');
        $anon->request('GET', '/yonetim/blog/yeni');
        self::assertResponseRedirects('/giris');

        $anon->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#haberler a[href="/blog"]');
        self::assertSelectorTextContains('#haberler a[href="/blog"]', 'Blog');
        self::assertSelectorExists('#soru-cevap a[href="/soru-cevap"]');

        $anon->request('GET', '/blog');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertResponseHeaderSame('Pragma', 'no-cache');
        self::assertSelectorTextContains('h1', 'Blog');
        self::assertSelectorTextContains('body', 'Henüz yayımlanmış blog yazısı yok.');

        $teacher = $this->browser();
        $this->loginAs($teacher, 'blog_flow_teacher@example.com', UserRole::Teacher);
        $teacher->request('GET', '/yonetim/blog');
        self::assertResponseStatusCodeSame(403);
        $teacher->request('POST', '/yonetim/blog/kategoriler', ['name' => 'Yetkisiz']);
        self::assertResponseStatusCodeSame(403);
        $teacher->request('GET', '/calisma-alani');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('a[href="/yonetim/blog"]');

        $student = $this->browser();
        $this->loginAs($student, 'blog_flow_student@example.com', UserRole::Student);
        $student->request('GET', '/yonetim/blog');
        self::assertResponseStatusCodeSame(403);
    }

    public function testFiveStepEditorialChainNewsIsolationCsrfAndNoStore(): void
    {
        $this->createPrivilegedUser('blog_flow_author@example.com', UserRole::Admin);
        $this->createPrivilegedUser('blog_flow_publisher@example.com', UserRole::Admin);

        // Seed an existing News item to confirm complete News <-> Blog separation.
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var UserRepository $users */
        $users = static::getContainer()->get(UserRepository::class);
        $newsAuthor = $users->findOneByNormalizedEmail('blog_flow_author@example.com');
        $newsPublisher = $users->findOneByNormalizedEmail('blog_flow_publisher@example.com');
        self::assertNotNull($newsAuthor);
        self::assertNotNull($newsPublisher);
        /** @var NewsArticleManager $news */
        $news = static::getContainer()->get(NewsArticleManager::class);
        $newsCat = $news->createCategory($newsAuthor, 'Haber İzole');
        $newsArticle = $news->createDraft(
            $newsAuthor,
            'CANARY_NEWS_ISOLATED_TITLE_77',
            'Bu haber kaydı blog akışına düşmemelidir.',
            'Bu haber yalnızca /haberler rotasından erişilebilir olmalıdır.',
            $newsCat->getId(),
        );
        $news->submitForReview($newsAuthor, $newsArticle);
        $news->publish($newsPublisher, $newsArticle);
        self::ensureKernelShutdown();

        // Step 1: Author navigates via Site Yönetimi -> Blog, creates category and draft.
        $author = $this->browser();
        $this->submitLogin($author, 'blog_flow_author@example.com');
        $author->request('GET', '/yonetim');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.panel-nav-group--site a[href="/yonetim/blog"]');

        $author->request('GET', '/yonetim/blog');
        self::assertResponseIsSuccessful();
        $author->submit($author->getCrawler()->selectButton('Kategori ekle')->form([
            'name' => 'Rehberlik',
        ]));
        self::assertResponseStatusCodeSame(303);
        $author->followRedirect();
        self::assertSelectorTextContains('body', 'Rehberlik');

        $author->request('GET', '/yonetim/blog/yeni');
        $categoryId = $author->getCrawler()->filter('select[name="category_id"] option')->eq(1)->attr('value');
        self::assertIsString($categoryId);
        $author->submit($author->getCrawler()->selectButton('Taslağı kaydet')->form([
            'title' => 'CANARY_BLOG_TITLE_11 Verimli Ders Planı',
            'summary' => 'Haftalık tekrar ve odak blokları üzerine kısa rehber.',
            'body' => "Her ders oturumunu 25 dakikalık bloklara ayırın.\nKısa tekrarlarla öğrendiklerinizi pekiştirin.",
            'category_id' => $categoryId,
        ]));
        self::assertResponseStatusCodeSame(303);
        $author->followRedirect();
        self::assertSelectorTextContains('[data-testid="blog-status-badge"]', 'Taslak');
        $adminShowPath = (string) parse_url((string) $author->getRequest()->getUri(), \PHP_URL_PATH);
        $id = basename($adminShowPath);

        // Step 2: Author opens preview (/yonetim/blog/{id}/gorunum); anon cannot see preview, list, or detail.
        $author->request('GET', '/yonetim/blog/'.$id.'/gorunum');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="public-blog-detail"]', 'CANARY_BLOG_TITLE_11');
        self::assertSelectorTextContains('[data-testid="public-blog-body"]', '25 dakikalık bloklara');

        $anon = $this->browser();
        $anon->request('GET', '/yonetim/blog/'.$id.'/gorunum');
        self::assertResponseRedirects('/giris');
        $anon->request('GET', '/blog');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('CANARY_BLOG_TITLE_11', (string) $anon->getResponse()->getContent());
        self::assertStringNotContainsString('CANARY_NEWS_ISOLATED_TITLE_77', (string) $anon->getResponse()->getContent());
        $anon->request('GET', '/blog/canary-blog-title-11-verimli-ders-plani');
        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');

        // News article slug must return 404 on /blog/{slug}.
        $anon->request('GET', '/blog/'.$newsArticle->getSlug());
        self::assertResponseStatusCodeSame(404);

        // Cross-type: submitting a NewsCategory UUID to Blog create form must return 422.
        self::getClient($author);
        $author->request('GET', '/yonetim/blog/yeni');
        $createToken = $author->getCrawler()->filter('input[name="create_token"]')->attr('value');
        $csrfToken = $author->getCrawler()->filter('input[name="_token"]')->attr('value');
        self::assertIsString($createToken);
        self::assertIsString($csrfToken);
        $author->request('POST', '/yonetim/blog', [
            '_token' => $csrfToken,
            'create_token' => $createToken,
            'title' => 'Yanlış Kategori Yazısı',
            'summary' => 'Haber kategorisi UUID ile blog oluşturma denemesi.',
            'body' => 'Bu deneme sunucu tarafında geçersiz kategori ile reddedilmelidir.',
            'category_id' => $newsCat->getId()->toRfc4122(),
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[role="alert"]', 'Seçilen blog kategorisi bulunamadı.');

        // Missing CSRF must be rejected with 403.
        $author->request('POST', '/yonetim/blog/'.$id.'/yayimla', [
            'expected_version' => '0',
            'expected_status' => 'draft',
        ]);
        self::assertResponseStatusCodeSame(403);

        // Step 3: Author direct POST to publish own draft must return 403; second admin publishes.
        $author->request('GET', $adminShowPath);
        self::assertSelectorExists('[data-testid="blog-publish-form"] button[disabled]');
        self::assertSelectorTextContains('[data-testid="blog-publish-form"] button[disabled]', 'Yayımla');
        $publishToken = $author->getCrawler()->filter('#blog-publish-token')->attr('value');
        self::assertIsString($publishToken);
        $author->request('POST', $adminShowPath.'/yayimla', [
            '_token' => $publishToken,
            'expected_version' => '0',
            'expected_status' => 'draft',
        ]);
        self::assertResponseStatusCodeSame(403);

        $publisher = $this->browser();
        $this->submitLogin($publisher, 'blog_flow_publisher@example.com');
        $publisher->request('GET', $adminShowPath);
        $publisher->submit($publisher->getCrawler()->selectButton('Yayımla')->form());
        self::assertResponseStatusCodeSame(303);
        $publisher->followRedirect();
        self::assertSelectorTextContains('[data-testid="blog-status-badge"]', 'Yayında');

        // Step 4: Visitor accesses / -> Blog -> /blog -> /blog/{slug}; isolated from /haberler and #haberler.
        self::getClient($anon);
        $anon->request('GET', '/');
        self::assertStringNotContainsString('CANARY_BLOG_TITLE_11', (string) $anon->getResponse()->getContent());
        self::assertSelectorTextContains('#haberler', 'CANARY_NEWS_ISOLATED_TITLE_77');

        $anon->request('GET', '/haberler');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('CANARY_NEWS_ISOLATED_TITLE_77', (string) $anon->getResponse()->getContent());
        self::assertStringNotContainsString('CANARY_BLOG_TITLE_11', (string) $anon->getResponse()->getContent());

        $anon->request('GET', '/haberler/canary-blog-title-11-verimli-ders-plani');
        self::assertResponseStatusCodeSame(404);

        $anon->request('GET', '/blog');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('[data-testid="public-blog-list"]', 'CANARY_BLOG_TITLE_11 Verimli Ders Planı');
        self::assertStringNotContainsString('CANARY_NEWS_ISOLATED_TITLE_77', (string) $anon->getResponse()->getContent());

        // Category filter valid & invalid.
        $anon->request('GET', '/blog?kategori=rehberlik');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="public-blog-list"]', 'CANARY_BLOG_TITLE_11 Verimli Ders Planı');
        $anon->request('GET', '/blog?kategori='.$newsCat->getSlug());
        self::assertResponseStatusCodeSame(404);

        $anon->request('GET', '/blog/canary-blog-title-11-verimli-ders-plani');
        self::assertResponseIsSuccessful();
        $ld = $anon->getCrawler()->filter('script[type="application/ld+json"]');
        self::assertCount(1, $ld);
        $data = json_decode($ld->text(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertSame('BlogPosting', $data['@type']);
        self::assertArrayHasKey('datePublished', $data);
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('h1', 'CANARY_BLOG_TITLE_11 Verimli Ders Planı');
        self::assertSelectorTextContains('[data-testid="public-blog-detail"]', 'Haftalık tekrar ve odak blokları');
        self::assertSelectorTextContains('[data-testid="public-blog-body"]', '25 dakikalık bloklara ayırın.');
        self::assertSelectorTextContains('[data-testid="public-blog-detail"]', 'Rehberlik');

        $anon->request('GET', '/sitemap.xml');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('/blog/canary-blog-title-11-verimli-ders-plani', (string) $anon->getResponse()->getContent());

        // Step 5: Unpublish removes post from /blog, /blog/{slug} -> 404, /sitemap.xml excludes it.
        self::getClient($publisher);
        $publisher->submit($publisher->getCrawler()->selectButton('Yayından kaldır')->form());
        self::assertResponseStatusCodeSame(303);
        $publisher->followRedirect();
        self::assertSelectorTextContains('[data-testid="blog-status-badge"]', 'Yayından kaldırıldı');

        self::getClient($anon);
        $anon->request('GET', '/blog');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertStringNotContainsString('CANARY_BLOG_TITLE_11', (string) $anon->getResponse()->getContent());
        self::assertSelectorTextContains('[data-testid="public-blog-empty"]', 'Henüz yayımlanmış blog yazısı yok.');

        $anon->request('GET', '/blog/canary-blog-title-11-verimli-ders-plani');
        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');

        $anon->request('GET', '/sitemap.xml');
        self::assertStringNotContainsString('/blog/canary-blog-title-11-verimli-ders-plani', (string) $anon->getResponse()->getContent());

        // Admin filter by status + category finds the unpublished record cleanly.
        self::getClient($publisher);
        $publisher->request('GET', '/yonetim/blog?durum=yayindan-kaldirildi&kategori='.$categoryId);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'CANARY_BLOG_TITLE_11 Verimli Ders Planı');
        $publisher->request('GET', '/yonetim/blog?durum=gecersiz');
        self::assertResponseStatusCodeSame(404);

        // Editing after unpublish keeps slug immutable; stale expected_version returns 409 without overwriting newer data.
        $publisher->request('GET', $adminShowPath.'/duzenle');
        self::assertResponseIsSuccessful();
        $staleForm = $publisher->getCrawler()->selectButton('Değişiklikleri kaydet')->form();
        $publisher->submit($publisher->getCrawler()->selectButton('Değişiklikleri kaydet')->form([
            'title' => 'Güncellenmiş Başlık İlk Slug Korunur',
            'summary' => 'Güncel kısa özet burada kaydedilir.',
            'body' => 'Yayından kaldırılan yazı düzenlendikten sonra eski URL korunur.',
            'category_id' => $categoryId,
        ]));
        self::assertResponseStatusCodeSame(303);
        $publisher->followRedirect();
        self::assertSelectorTextContains('h1', 'Güncellenmiş Başlık İlk Slug Korunur');
        self::assertSelectorTextContains('.aui-blog-show-tech', '/blog/canary-blog-title-11-verimli-ders-plani');

        $staleForm->setValues([
            'title' => 'Eski Form Üzerine Yazmamalı',
            'summary' => 'Eski form sürümü reddedilmelidir.',
            'body' => 'Eski sürüm numarası 409 çatışma dönmelidir.',
            'category_id' => $categoryId,
        ]);
        $publisher->submit($staleForm);
        self::assertResponseStatusCodeSame(409);
        $publisher->request('GET', $adminShowPath);
        self::assertSelectorTextContains('h1', 'Güncellenmiş Başlık İlk Slug Korunur');
    }

    private function browser(): KernelBrowser
    {
        self::ensureKernelShutdown();

        return static::createClient();
    }

    private function loginAs(KernelBrowser $client, string $email, UserRole $role): void
    {
        $this->createPrivilegedUser($email, $role);
        $this->submitLogin($client, $email);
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

    private function createPrivilegedUser(string $email, UserRole $role): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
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
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        \App\Tests\Support\SchoolListFixtures::completeTeacher($em, $user);
        self::ensureKernelShutdown();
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
            foreach (['blog_posts', 'blog_categories', 'news_articles', 'news_categories'] as $table) {
                if ($schema->tablesExist([$table])) {
                    $conn->executeStatement('DELETE FROM '.$table);
                }
            }
            if ($schema->tablesExist(['security_audit_events'])) {
                $conn->executeStatement("DELETE FROM security_audit_events WHERE action LIKE 'blog\\_%'");
            }
            if ($schema->tablesExist(['users'])) {
                $conn->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'blog_flow_%@example.com'");
            }
            self::ensureKernelShutdown();
        } catch (\Throwable) {
        }
    }
}
