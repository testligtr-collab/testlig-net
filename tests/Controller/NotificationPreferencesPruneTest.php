<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Entity\UserEmailDigest;
use App\Entity\UserNotification;
use App\Enum\NotificationType;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\UserRepository;
use App\Service\Notification\EmailDigest;
use App\Service\Notification\NotificationPublisher;
use App\Service\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;

final class NotificationPreferencesPruneTest extends WebTestCase
{
    public function testEmailTypeMuteKeepsInAppAndFiltersDigest(): void
    {
        $student = $this->user('notification_email_mute@example.com', UserRole::Student);
        self::ensureKernelShutdown();
        $client = $this->clientFor($student);
        $crawler = $client->request('GET', '/bildirimler/ayarlar');
        $token = (string) $crawler->filter('[data-testid="notification-settings-form"] input[name="_token"]')->attr('value');
        $all = array_map(static fn (NotificationType $t): string => $t->value, NotificationType::cases());
        $emailWithoutHomework = array_values(array_filter($all, static fn (string $v): bool => 'homework_assigned' !== $v));
        $client->request('POST', '/bildirimler/ayarlar', [
            '_token' => $token,
            'types' => $all,
            'email_types_present' => '1',
            'email_types' => $emailWithoutHomework,
            'email_digest' => '1',
        ]);
        self::assertResponseRedirects('/bildirimler/ayarlar', 303);

        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        $fresh = $users->find($student->getId());
        self::assertInstanceOf(User::class, $fresh);
        $publisher = static::getContainer()->get(NotificationPublisher::class);
        self::assertInstanceOf(NotificationPublisher::class, $publisher);
        $source = Uuid::v7();
        self::assertNotNull($publisher->deliver($fresh, NotificationType::HomeworkAssigned, 'Yeni ödev', 'Ödev', 'homework_assignment', $source, null, null, 'email-mute-homework'));
        $crawler = $client->request('GET', '/bildirimler');
        self::assertSelectorTextContains('[data-testid="notification-row"]', 'Yeni ödev');

        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $digestRow = $em->find(UserEmailDigest::class, $fresh->getId());
        self::assertInstanceOf(UserEmailDigest::class, $digestRow);
        $digest = static::getContainer()->get(EmailDigest::class);
        self::assertInstanceOf(EmailDigest::class, $digest);
        $content = $digest->contentFor($fresh, $digestRow, new \DateTimeImmutable('now'));
        self::assertSame([], $content['notifications']);
    }

    public function testPruneDeletesOnlyOldReadNotifications(): void
    {
        $student = $this->user('notification_prune@example.com', UserRole::Student);
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        $fresh = $users->find($student->getId());
        self::assertInstanceOf(User::class, $fresh);
        $oldRead = $this->publish($fresh, 'prune-old-read');
        $recentRead = $this->publish($fresh, 'prune-recent-read');
        $oldUnread = $this->publish($fresh, 'prune-old-unread');
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $em->getConnection()->executeStatement(
            'UPDATE user_notifications SET read_at = :old WHERE idempotency_key = :key',
            ['old' => '2026-01-01 00:00:00', 'key' => 'prune-old-read'],
        );
        $em->getConnection()->executeStatement(
            'UPDATE user_notifications SET read_at = :recent WHERE idempotency_key = :key',
            ['recent' => '2026-12-20 00:00:00', 'key' => 'prune-recent-read'],
        );
        $em->getConnection()->executeStatement(
            'UPDATE user_notifications SET created_at = :old WHERE idempotency_key = :key',
            ['old' => '2026-01-01 00:00:00', 'key' => 'prune-old-unread'],
        );
        unset($oldRead, $recentRead, $oldUnread);

        self::ensureKernelShutdown();
        self::bootKernel();
        $application = new Application(self::$kernel ?? self::bootKernel());
        $command = $application->find('app:notifications:prune');
        $tester = new CommandTester($command);
        self::assertSame(0, $tester->execute(['--dry-run' => true]));
        self::assertMatchesRegularExpression('/would_delete=\d+/', $tester->getDisplay());

        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        self::assertSame(1, (int) $em->getConnection()->fetchOne("SELECT COUNT(*) FROM user_notifications WHERE idempotency_key = 'prune-old-read'"));

        self::assertSame(0, $tester->execute([]));
        self::assertMatchesRegularExpression('/deleted=\d+/', $tester->getDisplay());
        self::assertSame(0, (int) $em->getConnection()->fetchOne("SELECT COUNT(*) FROM user_notifications WHERE idempotency_key = 'prune-old-read'"));
        self::assertSame(1, (int) $em->getConnection()->fetchOne("SELECT COUNT(*) FROM user_notifications WHERE idempotency_key = 'prune-recent-read'"));
        self::assertSame(1, (int) $em->getConnection()->fetchOne("SELECT COUNT(*) FROM user_notifications WHERE idempotency_key = 'prune-old-unread'"));
    }

    private function publish(User $recipient, string $key): UserNotification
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
        $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', 'Bildirim', 'Kullanıcı', $role);
        $user->markEmailVerified(new \DateTimeImmutable('2026-01-01 00:00:00'));
        $user->transitionTo(UserStatus::Active);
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
                $connection->executeStatement("DELETE FROM user_notifications WHERE idempotency_key LIKE 'email-mute-%' OR idempotency_key LIKE 'prune-%'");
            }
            $connection->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'notification_email_mute@example.com' OR normalized_email LIKE 'notification_prune@example.com'");
            $connection->close();
        } catch (\Throwable) {
        }
        parent::tearDown();
    }
}
