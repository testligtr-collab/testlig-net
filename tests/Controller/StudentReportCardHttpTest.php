<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Dto\StudentProfileRequest;
use App\Entity\User;
use App\Enum\GradeLevel;
use App\Enum\UserRole;
use App\Report\StudentReportCard;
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
 * Öğrenci karnesi: own card for the student, scoped routes for parent, teacher and institution.
 */
final class StudentReportCardHttpTest extends WebTestCase
{
    protected function setUp(): void
    {
        Clock::set(new NativeClock());
        $this->purge();
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        $this->purge();
        parent::tearDown();
    }

    public function testTermsFollowTheTurkishSchoolYear(): void
    {
        self::bootKernel();
        $card = static::getContainer()->get(StudentReportCard::class);
        self::assertInstanceOf(StudentReportCard::class, $card);

        Clock::set(new MockClock('2026-12-25 10:00:00', 'UTC'));
        self::assertSame(['2026–2027 1. dönem', '2025–2026 2. dönem', 'Tüm zamanlar'], array_column($card->periodChoices(), 'label'));
        $period = $card->period('bu-donem');
        self::assertSame('2026-08-31 21:00:00', $period['from']?->format('Y-m-d H:i:s'));
        self::assertSame('2027-01-31 21:00:00', $period['to']?->format('Y-m-d H:i:s'));

        Clock::set(new MockClock('2027-01-20 10:00:00', 'UTC'));
        self::assertSame('2026–2027 1. dönem', $card->period('bu-donem')['label']);

        Clock::set(new MockClock('2027-03-10 10:00:00', 'UTC'));
        self::assertSame('2026–2027 2. dönem', $card->period('bu-donem')['label']);
        self::assertSame('2026–2027 1. dönem', $card->period('gecen-donem')['label']);
        self::assertNull($card->period('tumu')['from']);
        self::ensureKernelShutdown();
    }

    public function testStudentReadsOwnCardAndOthersAreKeptOut(): void
    {
        $client = static::createClient();
        $client->request('GET', '/ogrenci/karnem');
        self::assertResponseRedirects('/giris');
        self::ensureKernelShutdown();

        $student = $this->createActive('card-student@example.com', UserRole::Student);
        $this->onboard($student);
        $teacher = $this->createActive('card-teacher@example.com', UserRole::Teacher);
        $parent = $this->createActive('card-parent@example.com', UserRole::Parent);
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        SchoolListFixtures::completeTeacher($em, $this->fresh($teacher->getEmail()));
        self::ensureKernelShutdown();

        $client = static::createClient();
        $client->loginUser($this->fresh($student->getEmail()));
        $client->request('GET', '/ogrenci/karnem');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
        self::assertSelectorTextContains('[data-testid="report-card-name"]', 'Ayşe Yılmaz');
        self::assertSelectorTextContains('[data-testid="report-card-tests"]', '0');
        self::assertSelectorTextContains('[data-testid="report-card-absent"]', '0 gün');
        self::assertSelectorTextContains('[data-testid="report-card-level"]', '1');
        self::assertSelectorTextContains('[data-testid="report-card-period"]', 'dönem');

        $client->request('GET', '/ogrenci/karnem?donem=tumu');
        self::assertSelectorTextContains('[data-testid="report-card-period"]', 'Tüm zamanlar');
        $client->request('GET', '/ogrenci/karnem?donem=<script>');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="report-card-period"]', 'dönem');

        $client->request('GET', '/ogrenci/karnem/yazdir?donem=tumu');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="report-card-print"]');
        self::assertCount(1, $client->getCrawler()->filter('[data-testid="report-card"]'));

        // A student cannot open teacher or institution class cards.
        $client->request('GET', '/ogretmen/siniflar/'.str_repeat('a', 20).'/karneler');
        self::assertContains($client->getResponse()->getStatusCode(), [403, 404]);

        $client->loginUser($this->fresh($teacher->getEmail()));
        $client->request('GET', '/ogrenci/karnem');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/ogretmen/siniflar/'.str_repeat('a', 20).'/karneler');
        self::assertResponseStatusCodeSame(404);

        $client->loginUser($this->fresh($parent->getEmail()));
        $client->request('GET', '/veli/cocuk/'.str_repeat('b', 20).'/karne');
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/veli/cocuk/'.str_repeat('b', 20).'/karne/yazdir');
        self::assertResponseStatusCodeSame(404);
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
