<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Dto\StudentProfileRequest;
use App\Entity\Institution;
use App\Entity\InstitutionMembership;
use App\Entity\User;
use App\Enum\GradeLevel;
use App\Enum\InstitutionMembershipRole;
use App\Enum\InstitutionType;
use App\Enum\TeacherAssignmentRole;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\InstitutionRepository;
use App\Repository\UserRepository;
use App\Service\AcademicYearManager;
use App\Service\ClassroomManager;
use App\Service\ClassroomStudentEnrollmentManager;
use App\Service\ClassroomTeacherAssignmentManager;
use App\Service\InstitutionCreator;
use App\Service\InstitutionMembershipManager;
use App\Service\InstitutionStatusManager;
use App\Service\InvitationCodeDigestHasher;
use App\Service\StudentProfileManager;
use App\Service\UserAccountLifecycle;
use App\Service\UserFactory;
use App\Tests\Support\QuestionBankDbCleanup;
use App\Tests\Support\SchoolListFixtures;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class InstitutionCalendarHttpTest extends WebTestCase
{
    private const PASSWORD = 'Guclu-Parola-123!';

    protected function setUp(): void
    {
        $this->purge();
    }

    protected function tearDown(): void
    {
        $this->purge();
        parent::tearDown();
    }

    public function testLeadershipCreatesAndCancelsWhileTeacherIsForbidden(): void
    {
        $refs = $this->bootCalendar();
        $teacher = $this->browser();
        $this->login($teacher, 'cal-teacher@example.com');
        $teacher->request('GET', '/kurum/takvim');
        self::assertResponseStatusCodeSame(403);

        $owner = $this->browser();
        $this->login($owner, 'cal-owner@example.com');
        $this->addEvent($owner, 'Kurum tatili', 'holiday', '', $refs['soon'], '');
        self::assertSame(1, $this->countEvents());
        self::assertSame(1, $this->auditCount('institution_event_created'));

        $page = (string) $owner->request('GET', '/kurum/takvim')->html();
        self::assertStringContainsString('Kurum tatili', $page);
        $reference = $this->eventReference('Kurum tatili');
        $owner->request('POST', '/kurum/takvim', [
            '_token' => $this->csrf($owner, 'institution_calendar'),
            'cancel' => $reference,
        ]);
        self::assertResponseRedirects('/kurum/takvim');
        self::assertSame(1, $this->countEvents());
        self::assertNotNull($this->cancelledAt('Kurum tatili'));
        self::assertSame(1, $this->auditCount('institution_event_cancelled'));
    }

    public function testStudentSeesOnlyOwnInstitutionAndClassroom(): void
    {
        $refs = $this->bootCalendar();
        $owner = $this->browser();
        $this->login($owner, 'cal-owner@example.com');
        $this->addEvent($owner, 'Kurum tatili', 'holiday', '', $refs['soon'], '');
        $this->addEvent($owner, '3-A gezisi', 'trip', $refs['a'], $refs['soon'], '');
        $this->addEvent($owner, '3-B sinavi', 'exam', $refs['b'], $refs['soon'], '');
        $this->addEvent($owner, 'Iptal edilecek', 'meeting', '', $refs['soon'], '');
        $owner->request('POST', '/kurum/takvim', [
            '_token' => $this->csrf($owner, 'institution_calendar'),
            'cancel' => $this->eventReference('Iptal edilecek'),
        ]);
        self::assertResponseRedirects('/kurum/takvim');

        $bora = $this->browser();
        $this->login($bora, 'cal-bora@example.com');
        $this->addEvent($bora, 'Bora gizli', 'other', '', $refs['soon'], '');

        $student = $this->browser();
        $this->login($student, 'cal-student@example.com');
        $student->request('GET', '/ogrenci/takvim');
        self::assertResponseIsSuccessful();
        $page = (string) $student->getResponse()->getContent();
        self::assertStringContainsString('Kurum tatili', $page);
        self::assertStringContainsString('3-A gezisi', $page);
        self::assertStringNotContainsString('3-B sinavi', $page);
        self::assertStringNotContainsString('Iptal edilecek', $page);
        self::assertStringNotContainsString('Bora gizli', $page);
        self::assertStringNotContainsString('style=', $page);
    }

    public function testTeacherSeesAssignedClassroomAndNotAnotherInstitution(): void
    {
        $refs = $this->bootCalendar();
        $owner = $this->browser();
        $this->login($owner, 'cal-owner@example.com');
        $this->addEvent($owner, 'Kurum tatili', 'holiday', '', $refs['soon'], '');
        $this->addEvent($owner, '3-A gezisi', 'trip', $refs['a'], $refs['soon'], '');
        $this->addEvent($owner, '3-B sinavi', 'exam', $refs['b'], $refs['soon'], '');

        $bora = $this->browser();
        $this->login($bora, 'cal-bora@example.com');
        $this->addEvent($bora, 'Bora gizli', 'other', '', $refs['soon'], '');

        $teacher = $this->browser();
        $this->login($teacher, 'cal-teacher@example.com');
        $teacher->request('GET', '/ogretmen/takvim');
        self::assertResponseIsSuccessful();
        $page = (string) $teacher->getResponse()->getContent();
        self::assertStringContainsString('Kurum tatili', $page);
        self::assertStringContainsString('3-B sinavi', $page);
        self::assertStringNotContainsString('3-A gezisi', $page);
        self::assertStringNotContainsString('Bora gizli', $page);

        $teacher->request('GET', '/ogrenci/takvim');
        self::assertResponseStatusCodeSame(403);
    }

    public function testInvalidDatesAreRejected(): void
    {
        $refs = $this->bootCalendar();
        $owner = $this->browser();
        $this->login($owner, 'cal-owner@example.com');
        $before = $this->countEvents();

        $owner->request('POST', '/kurum/takvim', [
            '_token' => $this->csrf($owner, 'institution_calendar'),
            'title' => 'Ters tarih',
            'kind' => 'exam',
            'starts_on' => $refs['soon'],
            'ends_on' => $refs['earlier'],
            'classroom' => '',
            'description' => '',
        ]);
        self::assertResponseRedirects('/kurum/takvim');
        $owner->followRedirect();
        self::assertStringContainsString('Bitiş tarihi başlangıçtan önce olamaz.', (string) $owner->getResponse()->getContent());

        $owner->request('POST', '/kurum/takvim', [
            '_token' => $this->csrf($owner, 'institution_calendar'),
            'title' => 'Cok ileri',
            'kind' => 'exam',
            'starts_on' => $refs['too_far'],
            'ends_on' => '',
            'classroom' => '',
            'description' => '',
        ]);
        self::assertResponseRedirects('/kurum/takvim');
        $owner->followRedirect();
        self::assertStringContainsString('Tarih en çok 1 yıl ileri olabilir.', (string) $owner->getResponse()->getContent());
        self::assertSame($before, $this->countEvents());
    }

    /**
     * @return array{a: string, b: string, soon: string, earlier: string, too_far: string}
     */
    private function bootCalendar(): array
    {
        $this->createActive('cal-sa@example.com', UserRole::SuperAdmin);
        $this->createActive('cal-owner@example.com', UserRole::User, 'Ada', 'Yilmaz');
        $this->createActive('cal-teacher@example.com', UserRole::Teacher, 'Ece', 'Ozturk');
        $this->createActive('cal-student@example.com', UserRole::Student, 'Can', 'Aydin');
        $this->createActive('cal-bora@example.com', UserRole::User, 'Bora', 'Demir');
        $this->openInstitution('cal-owner@example.com', 'Ada Koleji');
        $this->openInstitution('cal-bora@example.com', 'Bora Koleji');
        $this->addMember('cal-owner@example.com', 'cal-teacher@example.com', InstitutionMembershipRole::Teacher, 'Ada Koleji');
        $this->addMember('cal-owner@example.com', 'cal-student@example.com', InstitutionMembershipRole::Student, 'Ada Koleji');

        $today = new \DateTimeImmutable('today', new \DateTimeZone('Europe/Istanbul'));

        return $this->withKernel(function () use ($today): array {
            $c = static::getContainer();
            $years = $c->get(AcademicYearManager::class);
            $classrooms = $c->get(ClassroomManager::class);
            $enrollments = $c->get(ClassroomStudentEnrollmentManager::class);
            $teachers = $c->get(ClassroomTeacherAssignmentManager::class);
            $profiles = $c->get(StudentProfileManager::class);
            $hasher = $c->get(InvitationCodeDigestHasher::class);
            $em = $c->get(EntityManagerInterface::class);
            self::assertInstanceOf(AcademicYearManager::class, $years);
            self::assertInstanceOf(ClassroomManager::class, $classrooms);
            self::assertInstanceOf(ClassroomStudentEnrollmentManager::class, $enrollments);
            self::assertInstanceOf(ClassroomTeacherAssignmentManager::class, $teachers);
            self::assertInstanceOf(StudentProfileManager::class, $profiles);
            self::assertInstanceOf(InvitationCodeDigestHasher::class, $hasher);
            self::assertInstanceOf(EntityManagerInterface::class, $em);

            $owner = $this->user('cal-owner@example.com');
            $ada = $this->institution('Ada Koleji');
            $year = $years->createPlanned($ada, $owner, '2026-2027', new \DateTimeImmutable('2026-09-01'), new \DateTimeImmutable('2027-06-30'), 'setup');
            $years->activate($year, $owner, 'setup');
            $a = $classrooms->create($year, $owner, '3-A', GradeLevel::Grade3, 'setup', 'A');
            $b = $classrooms->create($year, $owner, '3-B', GradeLevel::Grade3, 'setup', 'B');
            $request = new StudentProfileRequest();
            $request->gradeLevel = GradeLevel::Grade3;
            $profiles->completeOnboarding($this->user('cal-student@example.com'), $request);
            $repo = $em->getRepository(InstitutionMembership::class);
            $student = $repo->findOneBy(['user' => $this->user('cal-student@example.com'), 'institution' => $ada]);
            $teacher = $repo->findOneBy(['user' => $this->user('cal-teacher@example.com'), 'institution' => $ada]);
            self::assertInstanceOf(InstitutionMembership::class, $student);
            self::assertInstanceOf(InstitutionMembership::class, $teacher);
            $enrollments->enroll($a, $owner, $student, 'setup');
            $teachers->assign($b, $owner, $teacher, TeacherAssignmentRole::HomeroomTeacher, 'setup');
            SchoolListFixtures::completeTeacher($em, $this->user('cal-teacher@example.com'));
            SchoolListFixtures::assignStudentSchool($em, $this->user('cal-student@example.com'));

            return [
                'a' => $hasher->workspaceReference('classroom', $a->getId()),
                'b' => $hasher->workspaceReference('classroom', $b->getId()),
                'soon' => $today->modify('+5 days')->format('Y-m-d'),
                'earlier' => $today->modify('+2 days')->format('Y-m-d'),
                'too_far' => $today->modify('+1 year +2 days')->format('Y-m-d'),
            ];
        });
    }

    private function addEvent(KernelBrowser $client, string $title, string $kind, string $classroom, string $startsOn, string $endsOn): void
    {
        $client->request('POST', '/kurum/takvim', [
            '_token' => $this->csrf($client, 'institution_calendar'),
            'title' => $title,
            'kind' => $kind,
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
            'classroom' => $classroom,
            'description' => $title.' ayrinti',
        ]);
        self::assertResponseRedirects('/kurum/takvim');
    }

    private function createActive(string $email, UserRole $role, string $first = 'Ayse', string $last = 'Yilmaz'): void
    {
        $this->withKernel(static function () use ($email, $role, $first, $last): void {
            $factory = static::getContainer()->get(UserFactory::class);
            $lifecycle = static::getContainer()->get(UserAccountLifecycle::class);
            $users = static::getContainer()->get(UserRepository::class);
            self::assertInstanceOf(UserFactory::class, $factory);
            self::assertInstanceOf(UserAccountLifecycle::class, $lifecycle);
            self::assertInstanceOf(UserRepository::class, $users);
            $initial = $role->isPrivilegedBootstrapRole() ? UserRole::Teacher : $role;
            $user = $factory->createAndPersist($email, self::PASSWORD, $first, $last, $initial);
            if (UserStatus::PendingVerification === $user->getStatus()) {
                $lifecycle->markEmailVerifiedAndActivate($user);
            }
            if ($initial !== $role) {
                $user->addGlobalRole($role);
                $users->save($user);
            }
        });
    }

    private function browser(): KernelBrowser
    {
        self::ensureKernelShutdown();

        return static::createClient();
    }

    private function login(KernelBrowser $client, string $email): void
    {
        $crawler = $client->request('GET', '/giris');
        $client->submit($crawler->selectButton('Giriş yap')->form([
            '_username' => $email,
            '_password' => self::PASSWORD,
        ]));
    }

    private function csrf(KernelBrowser $client, string $intention): string
    {
        $client->request('GET', '/kurum/takvim');
        $token = $client->getCrawler()->filter('input[name="_token"]')->attr('value');
        self::assertIsString($token);

        return $token;
    }

    private function openInstitution(string $ownerEmail, string $name): void
    {
        $this->withKernel(function () use ($ownerEmail, $name): void {
            $creator = static::getContainer()->get(InstitutionCreator::class);
            self::assertInstanceOf(InstitutionCreator::class, $creator);
            $creator->create($this->user('cal-sa@example.com'), $this->user($ownerEmail), $name, InstitutionType::School, 'setup');
        });
        $this->withKernel(function () use ($name): void {
            $status = static::getContainer()->get(InstitutionStatusManager::class);
            self::assertInstanceOf(InstitutionStatusManager::class, $status);
            $status->activate($this->institution($name), $this->user('cal-sa@example.com'), 'activate');
        });
    }

    private function addMember(string $actorEmail, string $subjectEmail, InstitutionMembershipRole $role, string $institutionName): void
    {
        $this->withKernel(function () use ($actorEmail, $subjectEmail, $role, $institutionName): void {
            $manager = static::getContainer()->get(InstitutionMembershipManager::class);
            self::assertInstanceOf(InstitutionMembershipManager::class, $manager);
            $manager->addMember($this->institution($institutionName), $this->user($actorEmail), $this->user($subjectEmail), $role, 'add_member');
        });
    }

    private function institution(string $name): Institution
    {
        $repo = static::getContainer()->get(InstitutionRepository::class);
        self::assertInstanceOf(InstitutionRepository::class, $repo);
        $institution = $repo->findOneByName($name);
        self::assertInstanceOf(Institution::class, $institution);

        return $institution;
    }

    private function user(string $email): User
    {
        $repo = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $repo);
        $user = $repo->findOneByEmail($email);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function withKernel(\Closure $callback): mixed
    {
        $kernel = static::createKernel();
        $kernel->boot();
        try {
            return $callback();
        } finally {
            $kernel->shutdown();
            static::ensureKernelShutdown();
        }
    }

    private function countEvents(): int
    {
        return (int) $this->scalar('SELECT COUNT(*) FROM institution_events');
    }

    private function auditCount(string $action): int
    {
        return (int) $this->scalar('SELECT COUNT(*) FROM security_audit_events WHERE action = ?', [$action]);
    }

    private function cancelledAt(string $title): ?string
    {
        $value = $this->scalar('SELECT cancelled_at FROM institution_events WHERE title = ?', [$title]);

        return '' === $value ? null : (string) $value;
    }

    private function eventReference(string $title): string
    {
        $reference = $this->withKernel(static function () use ($title): string {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            $hasher = static::getContainer()->get(InvitationCodeDigestHasher::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            self::assertInstanceOf(InvitationCodeDigestHasher::class, $hasher);
            $id = $em->getConnection()->fetchOne('SELECT id FROM institution_events WHERE title = ?', [$title]);
            self::assertNotFalse($id);
            $uuid = \Symfony\Component\Uid\Uuid::fromBinary((string) $id);

            return $hasher->workspaceReference('institution_event', $uuid);
        });
        self::assertIsString($reference);

        return $reference;
    }

    /**
     * @param list<mixed> $params
     */
    private function scalar(string $sql, array $params = []): int|string
    {
        $value = $this->withKernel(static function () use ($sql, $params): mixed {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);

            return $em->getConnection()->fetchOne($sql, $params);
        });

        return \is_int($value) || \is_string($value) ? $value : '';
    }

    private function purge(): void
    {
        try {
            self::ensureKernelShutdown();
            self::bootKernel();
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $connection = $em->getConnection();
            $schema = $connection->createSchemaManager();
            if ($schema->tablesExist(['homework_evaluations', 'homework_submissions'])) {
                $connection->executeStatement('UPDATE homework_submissions SET current_evaluation_id = NULL');
                $connection->executeStatement('UPDATE homework_evaluations SET supersedes_evaluation_id = NULL');
            }
            foreach ([
                'institution_events',
                'catalog_topic_assessments',
                'catalog_topic_lessons',
                'homework_evaluations',
                'homework_submission_attachments',
                'homework_submissions',
                'homework_recipients',
                'homework_assignments',
                'homework_definitions',
                'user_notifications',
            ] as $table) {
                if ($schema->tablesExist([$table])) {
                    $connection->executeStatement('DELETE FROM '.$table);
                }
            }
            QuestionBankDbCleanup::deleteTables($connection, [
                'classroom_teacher_assignments',
                'classroom_student_enrollments',
                'classrooms',
                'academic_years',
                'institution_memberships',
                'institutions',
                'student_profiles',
                'security_audit_events',
                'users',
            ]);
            self::ensureKernelShutdown();
        } catch (\Throwable) {
        }
    }
}
