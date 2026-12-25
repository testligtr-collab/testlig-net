<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Dto\StudentProfileRequest;
use App\Entity\User;
use App\Enum\GradeLevel;
use App\Enum\UserRole;
use App\Repository\UserRepository;
use App\Service\StudentProfileManager;
use App\Service\UserAccountLifecycle;
use App\Service\UserFactory;
use App\Tests\Support\QuestionBankDbCleanup;
use App\Tests\Support\SchoolListFixtures;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

/**
 * X03 oyunlaştırma: the student sees only their own points, level, streak and badges.
 */
final class StudentAchievementsHttpTest extends WebTestCase
{
    protected function setUp(): void
    {
        $this->purge();
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        $this->purge();
        parent::tearDown();
    }

    public function testAnonymousAndOtherRoles(): void
    {
        $client = static::createClient();
        $client->request('GET', '/ogrenci/rozetlerim');
        self::assertResponseRedirects('/giris');

        self::ensureKernelShutdown();
        $teacher = $this->createActive('ach-teacher@example.com', UserRole::Teacher);
        $client = static::createClient();
        $client->loginUser($this->fresh($teacher->getEmail()));
        $client->request('GET', '/ogrenci/rozetlerim');
        self::assertResponseStatusCodeSame(403);
    }

    public function testBadgesAreEarnedOnceFromTheStudentsOwnActivity(): void
    {
        $student = $this->createActive('ach-student@example.com', UserRole::Student);
        $other = $this->createActive('ach-other@example.com', UserRole::Student);
        $this->onboard($student);
        $this->onboard($other);

        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $connection = $em->getConnection();
        $id = $this->fresh($student->getEmail())->getId()->toBinary();
        // Thursday of ISO week 2026-W52: the week's quests are topics, mistakes and days (tests rests).
        $now = new \DateTimeImmutable('2026-12-24 10:00:00', new \DateTimeZone('UTC'));
        Clock::set(new MockClock($now));
        // Three completed topics on three consecutive days ending today, one mastered mistake.
        foreach ([0, 1, 2] as $daysAgo) {
            $at = $now->modify('-'.$daysAgo.' day')->format('Y-m-d H:i:s');
            $connection->executeStatement(
                'INSERT INTO student_topic_progress (user_id, topic_id, subject_slug, unit_slug, topic_slug, subject_name, topic_name, first_seen_at, last_seen_at, completed_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$id, 'topic-'.$daysAgo, 'matematik', 'unite', 'konu-'.$daysAgo, 'Matematik', 'Konu '.$daysAgo, $at, $at, $at],
            );
        }
        $connection->executeStatement('INSERT INTO student_mistake_mastery (user_id, item_key, mastered_at) VALUES (?, ?, ?)', [$id, 'abc:1', $now->format('Y-m-d H:i:s')]);
        self::ensureKernelShutdown();

        $client = static::createClient();
        $client->loginUser($this->fresh($student->getEmail()));
        $crawler = $client->request('GET', '/ogrenci/rozetlerim');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
        // 3 topics × 5 + 1 mistake × 3 + the finished "3 konu" weekly quest (30).
        self::assertSelectorTextSame('[data-testid="achievements-points"]', '48');
        self::assertCount(3, $crawler->filter('[data-testid="weekly-quests"] [data-quest]'));
        self::assertCount(0, $crawler->filter('[data-quest="tests"]'));
        self::assertCount(1, $crawler->filter('[data-quest="topics"].is-done'));
        self::assertSelectorTextContains('[data-quest="days"]', '3 / 4');
        self::assertSelectorTextContains('[data-quest="mistakes"]', '1 / 10');
        self::assertSelectorTextContains('[data-testid="achievements-streak"]', '3 gün');
        self::assertSelectorTextContains('[data-testid="achievements-earned"]', '2 /');
        self::assertCount(1, $crawler->filter('[data-badge="topic_1"].is-earned.is-new'));
        self::assertCount(1, $crawler->filter('[data-badge="streak_3"].is-earned'));
        self::assertCount(0, $crawler->filter('[data-badge="first_test"].is-earned'));
        self::assertSelectorTextContains('[data-badge="topics_10"]', '3 / 10');
        self::assertSame(2, $this->badgeCount());

        // Earned once: a second visit shows no "new" mark and stores nothing more.
        $crawler = $client->request('GET', '/ogrenci/rozetlerim');
        self::assertCount(0, $crawler->filter('.achievements-badge.is-new'));
        self::assertSame(2, $this->badgeCount());

        $client->request('GET', '/ogrenci');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-section="achievements"]', '48');
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        self::assertSame(1, (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM student_quest_completions'), 'The quest is stored once.');
        // X02 günlük plan: today's completed topic ticks "topic"; one mastered mistake is 1 / 3.
        self::assertSelectorTextSame('[data-testid="daily-plan-count"]', '1 / 3');
        self::assertSelectorExists('[data-plan="topic"].is-done');
        self::assertSelectorNotExists('[data-plan="test"].is-done');
        self::assertSelectorTextContains('[data-plan="mistakes"]', '1 / 3');
        self::assertSelectorNotExists('[data-testid="daily-plan-all-done"]');

        // Another student starts from zero and sees none of it.
        $client->loginUser($this->fresh($other->getEmail()));
        $client->request('GET', '/ogrenci/rozetlerim');
        self::assertSelectorTextSame('[data-testid="achievements-points"]', '0');
        self::assertSelectorTextContains('[data-testid="achievements-earned"]', '0 /');
        self::assertSame(2, $this->badgeCount());
    }

    private function badgeCount(): int
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM student_badges');
    }

    private function createActive(string $email, UserRole $role): User
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $factory = static::getContainer()->get(UserFactory::class);
        self::assertInstanceOf(UserFactory::class, $factory);
        $lifecycle = static::getContainer()->get(UserAccountLifecycle::class);
        self::assertInstanceOf(UserAccountLifecycle::class, $lifecycle);
        $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', 'Ayşe', 'Yılmaz', $role);
        $lifecycle->markEmailVerifiedAndActivate($user);
        self::ensureKernelShutdown();

        return $user;
    }

    private function onboard(User $user): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $fresh = $this->fresh($user->getEmail());
        $manager = static::getContainer()->get(StudentProfileManager::class);
        self::assertInstanceOf(StudentProfileManager::class, $manager);
        $dto = new StudentProfileRequest();
        $dto->gradeLevel = GradeLevel::Grade5;
        $manager->completeOnboarding($fresh, $dto);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        SchoolListFixtures::assignStudentSchool($em, $fresh);
        self::ensureKernelShutdown();
    }

    private function fresh(string $email): User
    {
        if (!static::$booted) {
            self::bootKernel();
        }
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        $user = $users->findOneBy(['email' => $email]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function purge(): void
    {
        try {
            self::ensureKernelShutdown();
            self::bootKernel();
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            QuestionBankDbCleanup::deleteTables($em->getConnection(), ['security_audit_events', 'users']);
        } catch (\Throwable) {
        }
        self::ensureKernelShutdown();
    }
}
