<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Enum\GradeLevel;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\UserRepository;
use App\Service\CatalogWriteService;
use App\Service\News\NewsArticleManager;
use App\Service\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class ContentSeoFlowTest extends WebTestCase
{
    public function testNewsSeoOverridesFallbacksAndJsonLdStayIntact(): void
    {
        $this->createPrivilegedUser('content_seo_news_author@example.com', UserRole::Admin);
        $this->createPrivilegedUser('content_seo_news_publisher@example.com', UserRole::Admin);
        $authorUser = $this->reloadUser('content_seo_news_author@example.com');
        $publisherUser = $this->reloadUser('content_seo_news_publisher@example.com');
        $news = $this->newsManager();
        $category = $news->createCategory($authorUser, 'SEO Kategori');

        $author = $this->browser();
        $this->submitLogin($author, 'content_seo_news_author@example.com');
        $author->request('GET', '/yonetim/haberler/yeni');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#news-seo-title');
        $author->submit($author->getCrawler()->selectButton('Taslağı kaydet')->form([
            'title' => 'SEO Haber Basligi',
            'summary' => 'SEO haber ozeti burada durur.',
            'body' => 'SEO haber govdesi yalnizca yayindan sonra gorunur.',
            'category_id' => $category->getId()->toRfc4122(),
            'seo_title' => '',
            'seo_description' => '',
            'og_title' => '',
            'og_description' => '',
        ]));
        $author->followRedirect();
        $id = basename((string) parse_url((string) $author->getRequest()->getUri(), \PHP_URL_PATH));
        $author->submit($author->getCrawler()->selectButton('İncelemeye gönder')->form());
        $author->followRedirect();

        $publisher = $this->browser();
        $this->submitLogin($publisher, 'content_seo_news_publisher@example.com');
        $publisher->request('GET', '/yonetim/haberler/'.$id);
        $publisher->submit($publisher->getCrawler()->selectButton('Yayımla')->form());
        $publisher->followRedirect();

        $public = $this->browser();
        $public->request('GET', '/haberler/seo-haber-basligi');
        self::assertResponseIsSuccessful();
        $this->assertMeta($public, 'SEO Haber Basligi — Testlig', 'SEO haber ozeti burada durur.', 'SEO Haber Basligi — Testlig', 'SEO haber ozeti burada durur.');
        self::assertSelectorTextContains('h1', 'SEO Haber Basligi');
        $ld = json_decode($public->getCrawler()->filter('script[type="application/ld+json"]')->text(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($ld);
        self::assertSame('SEO Haber Basligi', $ld['headline']);

        $news->returnToDraft($publisherUser, $newsArticle = $this->reloadArticle($id));
        self::getClient($author);
        $author->request('GET', '/yonetim/haberler/'.$id.'/duzenle');
        $author->submit($author->getCrawler()->selectButton('Taslağı güncelle')->form([
            'seo_title' => 'Ozel Haber Arama',
            'seo_description' => 'Ozel haber meta aciklamasi.',
            'og_title' => 'Ozel Haber Paylasim',
            'og_description' => 'Ozel haber paylasim aciklamasi.',
        ]));
        $author->followRedirect();
        $author->submit($author->getCrawler()->selectButton('İncelemeye gönder')->form());
        $author->followRedirect();
        self::getClient($publisher);
        $publisher->request('GET', '/yonetim/haberler/'.$id);
        $publisher->submit($publisher->getCrawler()->selectButton('Yayımla')->form());
        $publisher->followRedirect();

        self::getClient($public);
        $public->request('GET', '/haberler/seo-haber-basligi');
        $this->assertMeta($public, 'Ozel Haber Arama', 'Ozel haber meta aciklamasi.', 'Ozel Haber Paylasim', 'Ozel haber paylasim aciklamasi.');
        self::assertSelectorTextContains('h1', 'SEO Haber Basligi');
        $ld = json_decode($public->getCrawler()->filter('script[type="application/ld+json"]')->text(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($ld);
        self::assertSame('SEO Haber Basligi', $ld['headline']);
        self::assertSame('SEO haber ozeti burada durur.', $ld['description']);

        $this->createPrivilegedUser('content_seo_news_student@example.com', UserRole::Student);
        $student = $this->browser();
        $this->submitLogin($student, 'content_seo_news_student@example.com');
        $student->request('GET', '/yonetim/haberler/'.$id.'/duzenle');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        unset($newsArticle);
    }

    public function testCmsPageOpenGraphOverridesAndSearchFallback(): void
    {
        $this->createPrivilegedUser('content_seo_page_sa@example.com', UserRole::SuperAdmin);
        $sa = $this->browser();
        $this->submitLogin($sa, 'content_seo_page_sa@example.com');
        $sa->request('GET', '/yonetim/bolum/sayfalar/yeni');
        $sa->submit($sa->getCrawler()->selectButton('Taslağı kaydet')->form([
            'title' => 'SEO CMS Sayfa',
            'slug' => 'seo-cms-sayfa',
            'summary' => 'CMS sayfa ozeti burada yer alir.',
            'body' => 'CMS sayfa govdesi burada yer alir ve yayımlanır.',
            'seo_title' => 'CMS Arama Basligi',
            'seo_description' => '',
            'og_title' => '',
            'og_description' => 'CMS paylasim aciklamasi.',
        ]));
        self::assertResponseStatusCodeSame(303);
        $sa->followRedirect();
        $showPath = (string) parse_url((string) $sa->getRequest()->getUri(), \PHP_URL_PATH);
        $sa->submit($sa->getCrawler()->selectButton('Yayımla')->form());
        $sa->followRedirect();

        $anon = $this->browser();
        $anon->request('GET', '/sayfalar/seo-cms-sayfa');
        self::assertResponseIsSuccessful();
        $this->assertMeta($anon, 'CMS Arama Basligi', 'CMS sayfa ozeti burada yer alir.', 'CMS Arama Basligi', 'CMS paylasim aciklamasi.');
        self::assertSelectorTextContains('h1', 'SEO CMS Sayfa');
        unset($showPath);
    }

    public function testPublicLessonSeoOverridesAndUnauthorizedEdit(): void
    {
        $this->createPrivilegedUser('content_seo_catalog_admin@example.com', UserRole::Admin);
        $adminUser = $this->reloadUser('content_seo_catalog_admin@example.com');
        unset($adminUser);
        $writer = static::getContainer()->get(CatalogWriteService::class);
        self::assertInstanceOf(CatalogWriteService::class, $writer);
        $subject = $writer->createSubject(
            GradeLevel::Grade1,
            'SEO Matematik',
            'Kisa ders aciklamasi',
            1,
            'seo-matematik',
            seoTitle: 'Ozel Ders Arama',
            seoDescription: 'Ozel ders meta aciklamasi.',
            ogTitle: 'Ozel Ders Paylasim',
            ogDescription: 'Ozel ders paylasim aciklamasi.',
        );
        $writer->publishSubject($subject->getId());
        $plain = $writer->createSubject(GradeLevel::Grade1, 'SEO Fen', 'Fen ders aciklamasi', 2, 'seo-fen');
        $writer->publishSubject($plain->getId());

        $anon = $this->browser();
        $anon->request('GET', '/dersler/1/seo-matematik');
        self::assertResponseIsSuccessful();
        $this->assertMeta($anon, 'Ozel Ders Arama', 'Ozel ders meta aciklamasi.', 'Ozel Ders Paylasim', 'Ozel ders paylasim aciklamasi.');
        self::assertSelectorTextContains('h1', 'SEO Matematik');

        $anon->request('GET', '/dersler/1/seo-fen');
        self::assertResponseIsSuccessful();
        $this->assertMeta($anon, '1. sınıf SEO Fen — Testlig', 'Fen ders aciklamasi', '1. sınıf SEO Fen', 'Fen ders aciklamasi');

        $this->createPrivilegedUser('content_seo_catalog_student@example.com', UserRole::Student);
        $student = $this->browser();
        $this->submitLogin($student, 'content_seo_catalog_student@example.com');
        $student->request('GET', '/yonetim/mufredat/ders/'.$subject->getId()->toRfc4122().'/duzenle');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $admin = $this->browser();
        $this->submitLogin($admin, 'content_seo_catalog_admin@example.com');
        $admin->request('GET', '/yonetim/mufredat/ders/'.$plain->getId()->toRfc4122().'/duzenle');
        self::assertResponseIsSuccessful();
        $admin->submit($admin->getCrawler()->selectButton('Kaydet')->form([
            'catalog_subject[seoTitle]' => 'Fen Arama Basligi',
            'catalog_subject[seoDescription]' => 'Fen meta aciklamasi burada.',
        ]));
        $admin->followRedirect();

        self::getClient($anon);
        $anon->request('GET', '/dersler/1/seo-fen');
        $this->assertMeta($anon, 'Fen Arama Basligi', 'Fen meta aciklamasi burada.', 'Fen Arama Basligi', 'Fen meta aciklamasi burada.');
    }

    private function assertMeta(KernelBrowser $client, string $title, string $description, string $ogTitle, string $ogDescription): void
    {
        $crawler = $client->getCrawler();
        self::assertSame($title, $crawler->filter('head > title')->text());
        self::assertSame($description, (string) $crawler->filter('head > meta[name="description"]')->attr('content'));
        self::assertSame($ogTitle, (string) $crawler->filter('head > meta[property="og:title"]')->attr('content'));
        self::assertSame($ogDescription, (string) $crawler->filter('head > meta[property="og:description"]')->attr('content'));
    }

    private function browser(): KernelBrowser
    {
        self::ensureKernelShutdown();

        return static::createClient();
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

    private function reloadUser(string $email): User
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        $user = $users->findOneBy(['email' => $email]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function newsManager(): NewsArticleManager
    {
        if (!static::$booted) {
            self::bootKernel();
        }
        $manager = static::getContainer()->get(NewsArticleManager::class);
        self::assertInstanceOf(NewsArticleManager::class, $manager);

        return $manager;
    }

    private function reloadArticle(string $id): \App\Entity\NewsArticle
    {
        $article = $this->newsManager();
        unset($article);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $found = $em->find(\App\Entity\NewsArticle::class, \Symfony\Component\Uid\Uuid::fromString($id));
        self::assertInstanceOf(\App\Entity\NewsArticle::class, $found);

        return $found;
    }

    protected function tearDown(): void
    {
        try {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $connection = $em->getConnection();
            $schema = $connection->createSchemaManager();
            foreach ([
                'news_articles',
                'news_categories',
                'site_pages',
                'catalog_topics',
                'catalog_units',
                'catalog_subjects',
                'security_audit_events',
            ] as $table) {
                if ($schema->tablesExist([$table])) {
                    $connection->executeStatement('DELETE FROM '.$table);
                }
            }
            if ($schema->tablesExist(['users'])) {
                $connection->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'content_seo_%@example.com'");
            }
        } catch (\Throwable) {
        }
        parent::tearDown();
    }
}
