<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Enum\NotificationType;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\UserRepository;
use App\Service\Notification\NotificationPublisher;
use App\Service\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

final class NotificationControllerTest extends WebTestCase
{
    public function testOwnerCanMarkReadAndOtherUserGetsOpaque404(): void
    {
        $owner = $this->user('notification_flow_owner@example.com', UserRole::Student);
        $other = $this->user('notification_flow_other@example.com', UserRole::Student);
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        $owner = $users->find($owner->getId());
        self::assertInstanceOf(User::class, $owner);
        $notification = $this->publish($owner, 'notification-flow-owner');

        $ownerClient = $this->clientFor($owner);
        $crawler = $ownerClient->request('GET', '/bildirimler');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex, nofollow');
        self::assertSelectorTextContains('[data-testid="notification-row"]', 'Yeni ödev');
        $tokenNodes = $crawler->filter('[data-testid="notification-row"] form input[name="_token"]');
        self::assertGreaterThan(0, $tokenNodes->count());
        $token = $tokenNodes->attr('value');
        self::assertNotNull($token);
        $ownerClient->request('POST', '/bildirimler/'.$notification->getId()->toRfc4122().'/okundu', [
            '_token' => $token,
        ]);
        self::assertResponseRedirects('/bildirimler', 303);

        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        $other = $users->find($other->getId());
        self::assertInstanceOf(User::class, $other);
        $this->publish($other, 'notification-flow-other');

        self::ensureKernelShutdown();
        $otherClient = $this->clientFor($other);
        $crawler = $otherClient->request('GET', '/bildirimler');
        $tokenNodes = $crawler->filter('[data-testid="notification-row"] form input[name="_token"]');
        self::assertGreaterThan(0, $tokenNodes->count());
        $otherToken = $tokenNodes->attr('value');
        self::assertNotNull($otherToken);
        $otherClient->request('POST', '/bildirimler/'.$notification->getId()->toRfc4122().'/okundu', [
            '_token' => $otherToken,
        ]);
        self::assertResponseStatusCodeSame(404);
    }

    public function testMarkAllReadShowsSuccessFlash(): void
    {
        $owner = $this->user('notification_flow_markall@example.com', UserRole::Student);
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        $owner = $users->find($owner->getId());
        self::assertInstanceOf(User::class, $owner);
        $this->publish($owner, 'notification-flow-markall');

        $client = $this->clientFor($owner);
        $crawler = $client->request('GET', '/bildirimler');
        self::assertResponseIsSuccessful();
        $token = $crawler->filter('form[action="/bildirimler/tumunu-okundu"] input[name="_token"]')->attr('value');
        self::assertNotNull($token);

        $client->request('POST', '/bildirimler/tumunu-okundu', [
            '_token' => $token,
        ]);
        self::assertResponseRedirects('/bildirimler', 303);
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="notification-flash"]');
        self::assertSelectorTextContains('[data-testid="notification-flash"]', 'okundu olarak işaretlendi');
    }

    public function testAnonymousRedirectsAndAdminOverviewIsSuperAdminOnly(): void
    {
        $anon = static::createClient();
        $anon->request('GET', '/bildirimler');
        self::assertResponseRedirects('/giris');

        $admin = $this->user('notification_flow_admin@example.com', UserRole::Admin);
        self::ensureKernelShutdown();
        $adminClient = $this->clientFor($admin);
        $adminClient->request('GET', '/yonetim/bolum/bildirimler');
        self::assertResponseStatusCodeSame(403);

        $sa = $this->user('notification_flow_sa@example.com', UserRole::SuperAdmin);
        self::ensureKernelShutdown();
        $saClient = $this->clientFor($sa);
        $saClient->request('GET', '/yonetim/bolum/bildirimler');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorExists('[data-testid="admin-notifications-overview"]');
        self::assertSelectorTextNotContains('body', 'notification_flow_owner@example.com');
    }

    private function publish(User $recipient, string $key): \App\Entity\UserNotification
    {
        $publisher = static::getContainer()->get(NotificationPublisher::class);
        self::assertInstanceOf(NotificationPublisher::class, $publisher);
        $source = Uuid::v7();

        return $publisher->publish(
            $recipient,
            NotificationType::HomeworkAssigned,
            'Yeni ödev',
            'Sınıfına yeni bir ödev atandı.',
            'homework_assignment',
            $source,
            'app_student_homework_show',
            ['id' => $source->toRfc4122()],
            $key,
        );
    }

    private function user(string $email, UserRole $role): User
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $factory = static::getContainer()->get(UserFactory::class);
        self::assertInstanceOf(UserFactory::class, $factory);
        $initial = $role->isPrivilegedBootstrapRole() ? UserRole::Teacher : $role;
        $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', 'Bildirim', 'Kullanıcı', $initial);
        $user->markEmailVerified(new \DateTimeImmutable('2026-01-01 00:00:00'));
        $user->transitionTo(UserStatus::Active);
        if ($initial !== $role) {
            $user->addGlobalRole($role);
        }
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        $users->save($user);

        return $user;
    }

    private function clientFor(User $user): KernelBrowser
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        $client->loginUser($user);

        return $client;
    }

    protected function tearDown(): void
    {
        try {
            self::ensureKernelShutdown();
            self::bootKernel();
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $connection = $em->getConnection();
            if ($connection->createSchemaManager()->tablesExist(['user_notifications'])) {
                $connection->executeStatement("DELETE FROM user_notifications WHERE idempotency_key LIKE 'notification-flow-%'");
            }
            $connection->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'notification_flow_%@example.com'");
            $connection->close();
        } catch (\Throwable) {
        }
        parent::tearDown();
    }
}
