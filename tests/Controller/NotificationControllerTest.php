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

    public function testStaffRolesOpenNotificationsAndSupportInsideThePanelShell(): void
    {
        // Moderatör ve uzman/baş öğretmen bildirim ve destek sayfalarını stilsiz açıyordu (31.12.2026).
        foreach ([UserRole::Moderator, UserRole::ExpertTeacher, UserRole::HeadTeacher] as $i => $role) {
            $client = $this->clientFor($this->user('notification_flow_staff_'.$i.'@example.com', $role));
            foreach (['/bildirimler', '/destek'] as $path) {
                $client->request('GET', $path);
                self::assertResponseIsSuccessful();
                self::assertSelectorExists('.pui-shell');
                if (UserRole::Moderator === $role) {
                    // Öğretmen olmayan moderatör menüsünde öğretmene özel “Sınıfım için içerik” (403) görünmez.
                    self::assertSelectorNotExists('.pui-sidebar a[href="/ogretmen/sinif-icerikleri"]');
                }
            }
            self::ensureKernelShutdown();
        }
    }

    public function testStudentTurnsNotificationTypesOffAndOn(): void
    {
        $student = $this->user('notification_settings_student@example.com', UserRole::Student);
        $teacher = $this->user('notification_settings_teacher@example.com', UserRole::Teacher);
        self::ensureKernelShutdown();

        $client = $this->clientFor($student);
        $crawler = $client->request('GET', '/bildirimler/ayarlar');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        // Başvuru sonucu is always delivered and not shown to students; "çocuğum için yeni içerik" is parent-only.
        self::assertCount(\count(NotificationType::cases()) - 2, $crawler->filter('[data-testid="notification-settings-form"] input[name="types[]"]:checked'));
        self::assertCount(\count(NotificationType::cases()) - 2, $crawler->filter('[data-testid="notification-settings-form"] input[name="email_types[]"]:checked'));
        self::assertCount(0, $crawler->filter('[data-testid="notification-setting-child_new_content"]'));
        self::assertCount(0, $crawler->filter('[data-testid="notification-setting-application_decided"]'));

        $client->request('POST', '/bildirimler/ayarlar', ['_token' => 'bad', 'types' => []]);
        self::assertResponseStatusCodeSame(403);

        $token = (string) $crawler->filter('[data-testid="notification-settings-form"] input[name="_token"]')->attr('value');
        $allButHomework = array_values(array_filter(array_map(static fn (NotificationType $t): string => $t->value, NotificationType::cases()), static fn (string $v): bool => 'homework_assigned' !== $v));
        $client->request('POST', '/bildirimler/ayarlar', ['_token' => $token, 'types' => $allButHomework, 'email_types_present' => '1', 'email_types' => $allButHomework]);
        self::assertResponseRedirects('/bildirimler/ayarlar', 303);
        $crawler = $client->followRedirect();
        self::assertCount(0, $crawler->filter('[data-testid="notification-setting-homework_assigned"]:checked'));
        self::assertCount(0, $crawler->filter('[data-testid="notification-setting-email-homework_assigned"]:checked'));
        self::assertCount(1, $crawler->filter('[data-testid="notification-setting-badge_earned"]:checked'));

        $publisher = static::getContainer()->get(NotificationPublisher::class);
        self::assertInstanceOf(NotificationPublisher::class, $publisher);
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        $fresh = $users->find($student->getId());
        self::assertInstanceOf(User::class, $fresh);
        $source = Uuid::v7();
        self::assertNull($publisher->deliver($fresh, NotificationType::HomeworkAssigned, 'Yeni ödev', 'Ödev', 'homework_assignment', $source, null, null, 'settings-muted'));
        self::assertNotNull($publisher->deliver($fresh, NotificationType::BadgeEarned, 'Yeni rozet', 'Rozet', 'student_badge', $source, 'app_student_achievements', null, 'settings-badge'));

        // Turning it back on: the next homework notification arrives again.
        $allTypes = array_map(static fn (NotificationType $t): string => $t->value, NotificationType::cases());
        $client->request('POST', '/bildirimler/ayarlar', ['_token' => $token, 'types' => $allTypes, 'email_types_present' => '1', 'email_types' => $allTypes]);
        $fresh = $users->find($student->getId());
        self::assertInstanceOf(User::class, $fresh);
        self::assertNotNull($publisher->deliver($fresh, NotificationType::HomeworkAssigned, 'Yeni ödev', 'Ödev', 'homework_assignment', $source, null, null, 'settings-unmuted'));

        // The badge notification links to the student's badges page.
        $crawler = $client->request('GET', '/bildirimler');
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('[data-type="badge_earned"] a[href="/ogrenci/rozetlerim"]')->count());

        // A teacher only sees the types that can reach a teacher.
        self::ensureKernelShutdown();
        $client = $this->clientFor($teacher);
        $crawler = $client->request('GET', '/bildirimler/ayarlar');
        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('[data-testid="notification-settings-form"] input[name="types[]"]'));
        self::assertCount(1, $crawler->filter('[data-testid="notification-setting-announcement_published"]'));
    }

    public function testDailyEmailDigestIsOptInAndSentAtMostOncePerDay(): void
    {
        $student = $this->user('notification_digest_student@example.com', UserRole::Student);
        $quiet = $this->user('notification_digest_quiet@example.com', UserRole::Student);
        self::ensureKernelShutdown();

        $client = $this->clientFor($student);
        $crawler = $client->request('GET', '/bildirimler/ayarlar');
        self::assertSelectorNotExists('[data-testid="notification-setting-email-digest"]:checked');
        $token = (string) $crawler->filter('[data-testid="notification-settings-form"] input[name="_token"]')->attr('value');
        $all = array_map(static fn (NotificationType $t): string => $t->value, NotificationType::cases());
        $client->request('POST', '/bildirimler/ayarlar', ['_token' => $token, 'types' => $all, 'email_digest' => '1']);
        $crawler = $client->followRedirect();
        self::assertCount(1, $crawler->filter('[data-testid="notification-setting-email-digest"]:checked'));

        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        $fresh = $users->find($student->getId());
        self::assertInstanceOf(User::class, $fresh);
        $quietFresh = $users->find($quiet->getId());
        self::assertInstanceOf(User::class, $quietFresh);
        $this->publish($fresh, 'digest-one');
        $this->publish($quietFresh, 'digest-quiet');

        $digest = static::getContainer()->get(\App\Service\Notification\EmailDigest::class);
        self::assertInstanceOf(\App\Service\Notification\EmailDigest::class, $digest);
        self::assertSame(['sent' => 1, 'skipped' => 0, 'failed' => 0], $digest->sendDue(true), 'Dry run counts only.');
        self::assertSame(['sent' => 1, 'skipped' => 0, 'failed' => 0], $digest->sendDue());
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertNotNull($email);
        self::assertEmailAddressContains($email, 'To', 'notification_digest_student@example.com');
        self::assertEmailTextBodyContains($email, 'Yeni ödev');
        self::assertEmailTextBodyContains($email, '/bildirimler/ayarlar');

        // The same day: nothing more, even with a new notification.
        $this->publish($fresh, 'digest-two');
        self::assertSame(['sent' => 0, 'skipped' => 0, 'failed' => 0], $digest->sendDue());

        // Turning it off removes the subscription.
        $client->request('POST', '/bildirimler/ayarlar', ['_token' => $token, 'types' => $all]);
        $connection = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $connection);
        self::assertSame(0, (int) $connection->getConnection()->fetchOne('SELECT COUNT(*) FROM user_email_digests'));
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
                $connection->executeStatement("DELETE FROM user_notifications WHERE idempotency_key LIKE 'notification-flow-%' OR idempotency_key LIKE 'settings-%' OR idempotency_key LIKE 'digest-%'");
            }
            $connection->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'notification_flow_%@example.com' OR normalized_email LIKE 'notification_settings_%@example.com' OR normalized_email LIKE 'notification_digest_%@example.com'");
            $connection->close();
        } catch (\Throwable) {
        }
        parent::tearDown();
    }
}
