<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Enum\NewsArticleStatus;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\UserRepository;
use App\Service\News\NewsArticleManager;
use App\Service\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class NewsScheduleFlowTest extends WebTestCase
{
    public function testScheduledPublishHidesArticleUntilGoLive(): void
    {
        $this->createPrivilegedUser('news_sched_author@example.com', UserRole::Admin);
        $this->createPrivilegedUser('news_sched_publisher@example.com', UserRole::Admin);
        $authorUser = $this->reloadUser('news_sched_author@example.com');
        $publisherUser = $this->reloadUser('news_sched_publisher@example.com');
        $news = $this->newsManager();
        $category = $news->createCategory($authorUser, 'Zaman Kategori');
        $article = $news->createDraft(
            $authorUser,
            'Zamanlanmis Haber Basligi',
            'Zamanlanmis haber ozeti burada durur.',
            'Zamanlanmis haber govdesi yayin saatinden once gizlenir.',
            $category->getId(),
        );
        $news->submitForReview($authorUser, $article);
        $id = $article->getId()->toRfc4122();
        $slug = $article->getSlug();

        $author = $this->browser();
        $this->submitLogin($author, 'news_sched_author@example.com');
        $author->request('GET', '/yonetim/haberler/'.$id);
        $authorToken = $author->getCrawler()->filter('#news-publish-token')->attr('value');
        self::assertIsString($authorToken);
        $author->request('POST', '/yonetim/haberler/'.$id.'/yayimla', [
            '_token' => $authorToken,
            'publish_at' => '2099-01-01T12:00',
        ]);
        $author->followRedirect();
        self::assertSelectorTextContains('body', 'Haberi yazan, son düzenleyen veya incelemeye gönderen kişi yayımlayamaz.');

        $publisher = $this->browser();
        $this->submitLogin($publisher, 'news_sched_publisher@example.com');
        $publisher->request('GET', '/yonetim/haberler/'.$id);
        self::assertSelectorExists('#news-publish-at');
        $publisher->submit($publisher->getCrawler()->selectButton('Yayımla')->form([
            'publish_at' => '2000-01-01T12:00',
        ]));
        $publisher->followRedirect();
        self::assertSelectorTextContains('body', 'Yayın zamanı ileri bir saat olmalıdır.');
        self::assertSelectorTextContains('body', 'İncelemede');

        $publisher->request('GET', '/yonetim/haberler/'.$id);
        $publisher->submit($publisher->getCrawler()->selectButton('Yayımla')->form([
            'publish_at' => '2099-01-01T12:00',
        ]));
        $publisher->followRedirect();
        self::assertSelectorTextContains('body', 'Yayında');
        self::assertSelectorTextContains('body', 'Bu haber zamanlandı.');
        self::assertSelectorNotExists('a[href="/haberler/'.$slug.'"]');

        $publisher->request('GET', '/yonetim/haberler');
        self::assertSelectorTextContains('body', 'Zamanlandı');

        $public = $this->browser();
        $public->request('GET', '/haberler/'.$slug);
        self::assertResponseStatusCodeSame(404);
        $public->request('GET', '/haberler');
        self::assertStringNotContainsString('Zamanlanmis Haber Basligi', (string) $public->getResponse()->getContent());
        $public->request('GET', '/');
        self::assertStringNotContainsString('Zamanlanmis Haber Basligi', (string) $public->getResponse()->getContent());
        $public->request('GET', '/sitemap.xml');
        self::assertResponseIsSuccessful();
        $scheduledSitemap = (string) $public->getResponse()->getContent();
        self::assertStringContainsString('/haberler', $scheduledSitemap);
        self::assertStringNotContainsString('/haberler/'.$slug, $scheduledSitemap);

        $em = $this->entityManager();
        $em->getConnection()->executeStatement(
            'UPDATE news_articles SET published_at = ? WHERE slug = ?',
            [(new \DateTimeImmutable('-1 minute', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'), $slug],
        );
        $em->clear();

        self::getClient($public);
        $public->request('GET', '/haberler/'.$slug);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Zamanlanmis Haber Basligi');
        $public->request('GET', '/haberler');
        self::assertSelectorTextContains('body', 'Zamanlanmis Haber Basligi');
        $public->request('GET', '/');
        self::assertSelectorTextContains('#haberler', 'Zamanlanmis Haber Basligi');
        $public->request('GET', '/sitemap.xml');
        self::assertStringContainsString('/haberler/'.$slug, (string) $public->getResponse()->getContent());

        $reloaded = $news->createDraft(
            $authorUser,
            'Aninda Haber Basligi',
            'Aninda haber ozeti burada durur.',
            'Aninda haber govdesi hemen yayimlanir ve listede gorunur.',
            $category->getId(),
        );
        $news->submitForReview($authorUser, $reloaded);
        $news->publish($publisherUser, $reloaded);
        self::assertSame(NewsArticleStatus::Published, $reloaded->getStatus());

        unset($publisherUser);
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
        if (!static::$booted) {
            self::bootKernel();
        }
        /** @var UserRepository $users */
        $users = static::getContainer()->get(UserRepository::class);
        $user = $users->findOneByNormalizedEmail($email);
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

    private function entityManager(): EntityManagerInterface
    {
        if (!static::$booted) {
            self::bootKernel();
        }
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }

    protected function tearDown(): void
    {
        try {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $connection = $em->getConnection();
            $schema = $connection->createSchemaManager();
            if ($schema->tablesExist(['news_articles'])) {
                $connection->executeStatement('DELETE FROM news_articles');
            }
            if ($schema->tablesExist(['news_categories'])) {
                $connection->executeStatement('DELETE FROM news_categories');
            }
            if ($schema->tablesExist(['users'])) {
                $connection->executeStatement(
                    "DELETE FROM users WHERE normalized_email LIKE 'news_sched_%@example.com'",
                );
            }
        } catch (\Throwable) {
        }
        parent::tearDown();
    }
}
