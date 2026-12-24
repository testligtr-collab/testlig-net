<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\AcademicYear;
use App\Entity\Classroom;
use App\Entity\Institution;
use App\Entity\User;
use App\Enum\GradeLevel;
use App\Enum\InstitutionMembershipRole;
use App\Enum\InstitutionType;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\AcademicYearRepository;
use App\Repository\ClassroomRepository;
use App\Repository\InstitutionRepository;
use App\Repository\UserRepository;
use App\Service\AcademicYearManager;
use App\Service\ClassroomManager;
use App\Service\InstitutionCreator;
use App\Service\InstitutionMembershipManager;
use App\Service\InstitutionStatusManager;
use App\Service\InvitationCodeDigestHasher;
use App\Service\UserAccountLifecycle;
use App\Service\UserFactory;
use App\Tests\Support\QuestionBankDbCleanup;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Görev 82 PR B: institution leaders open username-based student accounts.
 */
final class InstitutionManagedStudentWriteTest extends WebTestCase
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

    public function testOwnerCreatesStudentsWhoSignInWithTheirCard(): void
    {
        $this->bootSchool();
        $classroom = $this->classroomReference('Bes A');

        $client = static::createClient();
        $this->login($client, 'ada-owner@example.com');
        $client->request('GET', '/kurum/siniflar/'.$classroom);
        self::assertSelectorExists('[data-testid="managed-student-new"]');

        $crawler = $client->request('GET', '/kurum/siniflar/'.$classroom.'/ogrenci-ekle');
        self::assertResponseIsSuccessful();
        $form = $crawler->selectButton('Hesapları oluştur')->form();
        $values = $form->getPhpValues();
        $values['first_name'][0] = 'Çağrı';
        $values['last_name'][0] = 'Öztürk';
        $values['school_number'][0] = '101';
        $values['first_name'][1] = 'Elif';
        $values['last_name'][1] = 'Şahin';
        $values['school_number'][1] = '102';
        $values['parent_notice'] = '1';
        $client->request('POST', $form->getUri(), $values);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');

        $html = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('ao.101', $html);
        self::assertStringContainsString('ao.102', $html);
        self::assertMatchesRegularExpression('/<td data-label="Şifre"><code>[a-z]+-[2-9]{2}-[a-z]+<\/code>/', $html);
        $password = $this->passwordFrom($client);
        self::assertSelectorNotExists('[data-testid="managed-errors"]');

        self::assertSame(2, $this->countTable('classroom_student_enrollments'));
        self::assertSame(2, (int) $this->scalar("SELECT COUNT(*) FROM security_audit_events WHERE action = 'institution_managed_student_created'"));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM users WHERE password LIKE ?', ['%'.$password.'%']));
        self::assertSame('101', $this->scalar("SELECT school_number FROM institution_memberships m JOIN users u ON u.id = m.user_id WHERE u.username = 'ao.101'"));

        self::ensureKernelShutdown();
        $student = static::createClient();
        $crawler = $student->request('GET', '/giris');
        $student->submit($crawler->selectButton('Giriş yap')->form(['_username' => 'AO.101', '_password' => $password]));
        self::assertResponseRedirects('/ogrenci');
    }

    public function testNoticeAndDuplicateSchoolNumbersAreRejected(): void
    {
        $this->bootSchool();
        $classroom = $this->classroomReference('Bes A');
        $client = static::createClient();
        $this->login($client, 'ada-owner@example.com');
        $token = $this->formToken($client, $classroom);

        $client->request('POST', '/kurum/siniflar/'.$classroom.'/ogrenci-ekle', [
            '_token' => $token,
            'first_name' => ['Ali'], 'last_name' => ['Kaya'], 'school_number' => ['201'],
        ]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('aydınlatma metnini', (string) $client->getResponse()->getContent());
        self::assertSame(0, $this->countTable('classroom_student_enrollments'));

        $client->request('POST', '/kurum/siniflar/'.$classroom.'/ogrenci-ekle', [
            '_token' => $token,
            'parent_notice' => '1',
            'first_name' => ['Ali', 'Veli', 'Can'], 'last_name' => ['Kaya', 'Kaya', 'Er'], 'school_number' => ['201', '201', '%%'],
        ]);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="managed-errors"]');
        self::assertSame(1, $this->countTable('classroom_student_enrollments'));

        $client->request('POST', '/kurum/siniflar/'.$classroom.'/ogrenci-ekle', [
            '_token' => $token,
            'parent_notice' => '1',
            'first_name' => ['Deniz'], 'last_name' => ['Ak'], 'school_number' => ['201'],
        ]);
        self::assertStringContainsString('201 numaralı öğrenci kurumda zaten kayıtlı', (string) $client->getResponse()->getContent());
        self::assertSame(1, $this->countTable('classroom_student_enrollments'));
    }

    public function testOtherInstitutionAndBadTokenCannotCreate(): void
    {
        $this->bootSchool();
        $classroom = $this->classroomReference('Bes A');
        $client = static::createClient();
        $this->login($client, 'bora-owner@example.com');
        $client->request('GET', '/kurum/siniflar/'.$classroom.'/ogrenci-ekle');
        self::assertResponseStatusCodeSame(404);

        self::ensureKernelShutdown();
        $client = static::createClient();
        $this->login($client, 'ada-owner@example.com');
        $client->request('POST', '/kurum/siniflar/'.$classroom.'/ogrenci-ekle', [
            '_token' => 'bad', 'parent_notice' => '1',
            'first_name' => ['Ali'], 'last_name' => ['Kaya'], 'school_number' => ['301'],
        ]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->countTable('classroom_student_enrollments'));
    }

    public function testResetIssuesANewPasswordAndRetiresTheOldOne(): void
    {
        $this->bootSchool();
        $this->addMember('ada-owner@example.com', 'mina-manager@example.com', InstitutionMembershipRole::Manager, 'Ada Okulu');
        $classroom = $this->classroomReference('Bes A');
        $client = static::createClient();
        $this->login($client, 'mina-manager@example.com');
        $token = $this->formToken($client, $classroom);
        $client->request('POST', '/kurum/siniflar/'.$classroom.'/ogrenci-ekle', [
            '_token' => $token, 'parent_notice' => '1',
            'first_name' => ['Ali'], 'last_name' => ['Kaya'], 'school_number' => ['401'],
        ]);
        $old = $this->passwordFrom($client);

        $crawler = $client->request('GET', '/kurum/siniflar/'.$classroom);
        $client->submit($crawler->selectButton('Şifre yenile')->form());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Yeni şifre hazır', (string) $client->getResponse()->getContent());
        $new = $this->passwordFrom($client);
        self::assertNotSame($old, $new);
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM security_audit_events WHERE action = 'institution_managed_student_password_reset'"));

        self::ensureKernelShutdown();
        $student = static::createClient();
        $crawler = $student->request('GET', '/giris');
        $student->submit($crawler->selectButton('Giriş yap')->form(['_username' => 'ao.401', '_password' => $old]));
        self::assertResponseRedirects('/giris');
        self::ensureKernelShutdown();
        $student = static::createClient();
        $crawler = $student->request('GET', '/giris');
        $student->submit($crawler->selectButton('Giriş yap')->form(['_username' => 'ao.401', '_password' => $new]));
        self::assertResponseRedirects('/ogrenci');
    }

    private function passwordFrom(KernelBrowser $client): string
    {
        $matches = [];
        if (1 !== preg_match('/<td data-label="Şifre"><code>([^<]+)<\/code>/', (string) $client->getResponse()->getContent(), $matches)) {
            self::fail('Password cell missing.');
        }

        return $matches[1];
    }

    private function formToken(KernelBrowser $client, string $classroom): string
    {
        $crawler = $client->request('GET', '/kurum/siniflar/'.$classroom.'/ogrenci-ekle');

        return (string) $crawler->filter('input[name="_token"]')->attr('value');
    }

    private function bootSchool(): void
    {
        $this->createActive('workspace-sa@example.com', UserRole::SuperAdmin);
        $this->createActive('ada-owner@example.com', UserRole::User, 'Ada', 'Yılmaz');
        $this->createActive('bora-owner@example.com', UserRole::User, 'Bora', 'Demir');
        $this->createActive('mina-manager@example.com', UserRole::User, 'Mina', 'Kurt');
        $this->openInstitution('ada-owner@example.com', 'Ada Okulu');
        $this->openInstitution('bora-owner@example.com', 'Bora Okulu');
        $this->openYear('ada-owner@example.com', 'Ada Okulu', 'Ada Donemi');
        $this->seedClassroom('ada-owner@example.com', 'Ada Donemi', 'Bes A', GradeLevel::Grade5, 24);
        $this->seedClassroom('ada-owner@example.com', 'Ada Donemi', 'Bes B', GradeLevel::Grade5, 24);
        $this->seedClassroom('ada-owner@example.com', 'Ada Donemi', 'Tek Kisi', GradeLevel::Grade5, 1);
        $this->activateYear('ada-owner@example.com', 'Ada Donemi');
    }

    /**
     * @param list<mixed> $params
     */
    private function scalar(string $sql, array $params = []): mixed
    {
        $value = null;
        $this->withKernel(static function () use ($sql, $params, &$value): void {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $value = $em->getConnection()->fetchOne($sql, $params);
        });

        return $value;
    }

    private function classroomReference(string $name): string
    {
        $reference = '';
        $this->withKernel(static function () use ($name, &$reference): void {
            $rooms = static::getContainer()->get(ClassroomRepository::class);
            $hasher = static::getContainer()->get(InvitationCodeDigestHasher::class);
            self::assertInstanceOf(ClassroomRepository::class, $rooms);
            self::assertInstanceOf(InvitationCodeDigestHasher::class, $hasher);
            $classroom = $rooms->findOneBy(['name' => $name]);
            self::assertInstanceOf(Classroom::class, $classroom);
            $reference = $hasher->workspaceReference('classroom', $classroom->getId());
        });

        return $reference;
    }

    private function countTable(string $table): int
    {
        return (int) $this->scalar('SELECT COUNT(*) FROM '.$table);
    }

    private function seedClassroom(string $ownerEmail, string $yearName, string $classroomName, GradeLevel $grade, int $capacity): void
    {
        $this->withKernel(function () use ($ownerEmail, $yearName, $classroomName, $grade, $capacity): void {
            $years = static::getContainer()->get(AcademicYearRepository::class);
            $classrooms = static::getContainer()->get(ClassroomManager::class);
            self::assertInstanceOf(AcademicYearRepository::class, $years);
            self::assertInstanceOf(ClassroomManager::class, $classrooms);
            $year = $years->findOneBy(['name' => $yearName]);
            self::assertInstanceOf(AcademicYear::class, $year);
            $classrooms->create($year, $this->user($ownerEmail), $classroomName, $grade, 'panel_create', 'A', $capacity);
        });
    }

    private function activateYear(string $ownerEmail, string $yearName): void
    {
        $this->withKernel(function () use ($ownerEmail, $yearName): void {
            $years = static::getContainer()->get(AcademicYearRepository::class);
            $manager = static::getContainer()->get(AcademicYearManager::class);
            self::assertInstanceOf(AcademicYearRepository::class, $years);
            self::assertInstanceOf(AcademicYearManager::class, $manager);
            $year = $years->findOneBy(['name' => $yearName]);
            self::assertInstanceOf(AcademicYear::class, $year);
            $manager->activate($year, $this->user($ownerEmail), 'open_year');
        });
    }

    private function openYear(string $ownerEmail, string $institutionName, string $yearName): void
    {
        $this->withKernel(function () use ($ownerEmail, $institutionName, $yearName): void {
            $years = static::getContainer()->get(AcademicYearManager::class);
            self::assertInstanceOf(AcademicYearManager::class, $years);
            $years->createPlanned(
                $this->institution($institutionName),
                $this->user($ownerEmail),
                $yearName,
                new \DateTimeImmutable('2026-09-01'),
                new \DateTimeImmutable('2027-06-15'),
                'create_year',
            );
        });
    }

    private function openInstitution(string $ownerEmail, string $name): void
    {
        $this->withKernel(function () use ($ownerEmail, $name): void {
            $creator = static::getContainer()->get(InstitutionCreator::class);
            self::assertInstanceOf(InstitutionCreator::class, $creator);
            $creator->create($this->user('workspace-sa@example.com'), $this->user($ownerEmail), $name, InstitutionType::School, 'setup');
        });
        $this->withKernel(function () use ($name): void {
            $status = static::getContainer()->get(InstitutionStatusManager::class);
            self::assertInstanceOf(InstitutionStatusManager::class, $status);
            $status->activate($this->institution($name), $this->user('workspace-sa@example.com'), 'activate');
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
        $institution = $repo->findOneBy(['name' => $name]);
        self::assertInstanceOf(Institution::class, $institution);

        return $institution;
    }

    private function user(string $email): User
    {
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        $user = $users->findOneBy(['email' => $email]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function withKernel(callable $callback): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $callback();
        self::ensureKernelShutdown();
    }

    private function login(KernelBrowser $client, string $email): void
    {
        $crawler = $client->request('GET', '/giris');
        $client->submit($crawler->selectButton('Giriş yap')->form([
            '_username' => $email,
            '_password' => self::PASSWORD,
        ]));
    }

    private function createActive(string $email, UserRole $role, string $first = 'Ayşe', string $last = 'Yılmaz'): void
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

    private function purge(): void
    {
        try {
            self::ensureKernelShutdown();
            self::bootKernel();
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            QuestionBankDbCleanup::deleteTables($em->getConnection(), [
                'institution_student_invite_pending_guards',
                'institution_student_invitations',
                'institution_teacher_invite_pending_guards',
                'institution_teacher_invitations',
                'academic_year_student_enrollment_guards',
                'classroom_student_enrollments',
                'classroom_teacher_active_guards',
                'classroom_homeroom_guards',
                'classroom_teacher_assignments',
                'classrooms',
                'institution_active_academic_year_guards',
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
