<?php

declare(strict_types=1);

namespace App\Tests\Service\Notification;

use App\Enum\NotificationType;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\UserRepository;
use App\Service\Notification\NotificationPublisher;
use App\Service\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class NotificationPublisherTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $this->em = $em;
        $this->cleanup();
    }

    protected function tearDown(): void
    {
        $this->cleanup();
        parent::tearDown();
    }

    public function testPublishIsIdempotentAndStoresOnlyBoundedPlainText(): void
    {
        $factory = static::getContainer()->get(UserFactory::class);
        self::assertInstanceOf(UserFactory::class, $factory);
        $user = $factory->createAndPersist(
            'notification_publisher_owner@example.com',
            'Guclu-Parola-123!',
            'Bildirim',
            'Sahibi',
            UserRole::Student,
        );
        $user->markEmailVerified(new \DateTimeImmutable('2026-01-01 00:00:00'));
        $user->transitionTo(UserStatus::Active);
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        $users->save($user);

        $publisher = static::getContainer()->get(NotificationPublisher::class);
        self::assertInstanceOf(NotificationPublisher::class, $publisher);
        $sourceId = Uuid::v7();
        $first = $publisher->publish(
            $user,
            NotificationType::HomeworkAssigned,
            ' <b>Yeni ödev</b> ',
            '<script>ignored</script> Sınıfına yeni bir ödev atandı.',
            'homework_assignment',
            $sourceId,
            'app_student_homework_show',
            ['id' => $sourceId->toRfc4122()],
            'notification-publisher-idempotency',
        );
        $second = $publisher->publish(
            $user,
            NotificationType::HomeworkAssigned,
            'Başka başlık',
            'Başka gövde',
            'homework_assignment',
            $sourceId,
            'app_student_homework_show',
            ['id' => $sourceId->toRfc4122()],
            'notification-publisher-idempotency',
        );

        self::assertTrue($first->getId()->equals($second->getId()));
        self::assertSame('Yeni ödev', $first->getTitle());
        self::assertStringNotContainsString('<', $first->getBody());
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM user_notifications WHERE idempotency_key = 'notification-publisher-idempotency'",
        ));
    }

    private function cleanup(): void
    {
        $connection = $this->em->getConnection();
        $schema = $connection->createSchemaManager();
        if ($schema->tablesExist(['user_notifications'])) {
            $connection->executeStatement("DELETE FROM user_notifications WHERE idempotency_key = 'notification-publisher-idempotency'");
        }
        if ($schema->tablesExist(['users'])) {
            $connection->executeStatement("DELETE FROM users WHERE normalized_email = 'notification_publisher_owner@example.com'");
        }
    }
}
