<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\AcademicYear;
use App\Entity\Institution;
use App\Entity\User;
use App\Enum\GradeLevel;
use App\Enum\InstitutionType;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\AcademicYearRepository;
use App\Repository\InstitutionRepository;
use App\Repository\UserRepository;
use App\School\SchoolSpreadsheet;
use App\Service\AcademicYearManager;
use App\Service\ClassroomManager;
use App\Service\InstitutionCreator;
use App\Service\InstitutionStatusManager;
use App\Service\UserAccountLifecycle;
use App\Service\UserFactory;
use App\Tests\Support\QuestionBankDbCleanup;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Görev 82 PR C: bulk student accounts from an Excel/CSV file.
 */
final class InstitutionStudentImportTest extends WebTestCase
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

    public function testTemplatesDownload(): void
    {
        $this->bootSchool();
        $client = static::createClient();
        $this->login($client, 'ada-owner@example.com');
        $client->request('GET', '/kurum/ogrenciler');
        self::assertSelectorExists('[data-testid="student-import-link"]');
        $client->request('GET', '/kurum/ogrenciler/toplu-ekle/sablon.csv');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('ad;soyad;okul_no;sinif;sube', (string) $client->getResponse()->getContent());
        $client->request('GET', '/kurum/ogrenciler/toplu-ekle/sablon.xlsx');
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('PK', (string) $client->getResponse()->getContent());
    }

    public function testCsvPreviewCreatesNothingAndConfirmCreatesValidRows(): void
    {
        $this->bootSchool();
        $this->seedSection('ada-owner@example.com', 'Ada Donemi', 'Alti C', GradeLevel::Grade6, 'C');
        $client = static::createClient();
        $this->login($client, 'ada-owner@example.com');

        $csv = "Ad;Soyadı;Okul No;Sınıf;Şube\n"
            ."Çağrı;Öztürk;601;6;c\n"
            ."İpek;Şen;602;6;C\n"
            ."Kopya;Satır;602;6;C\n"
            ."Belirsiz;Sınıf;603;5;A\n"
            ."Yok;Sınıf;604;7;D\n"
            .";Adsız;605;6;C\n"
            ."=HYPERLINK(1);X;606;9;Z\n";
        $crawler = $this->upload($client, $csv, 'liste.csv');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="import-summary"]', '2 öğrenci eklenmeye hazır');
        $errors = $crawler->filter('[data-testid="managed-errors"] li');
        self::assertCount(5, $errors);
        self::assertStringContainsString('dosyada iki kez', $errors->eq(0)->text());
        self::assertStringContainsString('birden çok sınıf', $errors->eq(1)->text());
        self::assertSame(0, $this->countTable('classroom_student_enrollments'));

        $form = $crawler->selectButton('2 hesabı oluştur')->form();
        $values = $form->getPhpValues();
        $client->request('POST', $form->getUri(), $values);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->countTable('classroom_student_enrollments'));

        $values['parent_notice'] = '1';
        $crawler = $client->request('POST', $form->getUri(), $values);
        self::assertResponseIsSuccessful();
        $html = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('ao.601', $html);
        self::assertStringContainsString('ao.602', $html);
        self::assertStringContainsString('Alti C', $html);
        self::assertSame(2, $this->countTable('classroom_student_enrollments'));

        $client->request('POST', $form->getUri(), $values);
        self::assertSelectorExists('[data-testid="managed-errors"]');
        self::assertSame(2, $this->countTable('classroom_student_enrollments'));
        $report = $client->getCrawler()->selectButton('Eklenemeyenleri indir (CSV)')->form();
        $reportValues = $report->getPhpValues();
        $reportValues['errors'][0]['name'] = '=cmd|calc';
        $client->request('POST', $report->getUri(), $reportValues);
        self::assertResponseIsSuccessful();
        $out = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('satir;ad_soyad;okul_no;sorun', $out);
        self::assertStringNotContainsString(';=cmd', $out);
    }

    public function testXlsxUploadIsRead(): void
    {
        $this->bootSchool();
        $this->seedSection('ada-owner@example.com', 'Ada Donemi', 'Alti C', GradeLevel::Grade6, 'C');
        $client = static::createClient();
        $this->login($client, 'ada-owner@example.com');
        $xlsx = (new SchoolSpreadsheet())->xlsxFromRows([
            ['ad', 'soyad', 'okul_no', 'sinif', 'sube'],
            ['Elif', 'Yılmaz', '701', '6', 'C'],
        ]);
        $this->upload($client, $xlsx, 'liste.xlsx');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="import-summary"]', '1 öğrenci eklenmeye hazır');
    }

    public function testBadFilesAndOutsidersAreRejected(): void
    {
        $this->bootSchool();
        $client = static::createClient();
        $this->login($client, 'ada-owner@example.com');
        $this->upload($client, "isim;numara\nA;1\n", 'liste.csv');
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-testid="import-error"]', 'Eksik');
        $this->upload($client, 'x', 'liste.pdf');
        self::assertResponseStatusCodeSame(422);

        $client->request('POST', '/kurum/ogrenciler/toplu-ekle/onayla', ['_token' => 'bad']);
        self::assertResponseStatusCodeSame(403);

        self::ensureKernelShutdown();
        $this->createActive('plain-import@example.com', UserRole::Student);
        $client = static::createClient();
        $this->login($client, 'plain-import@example.com');
        $client->request('GET', '/kurum/ogrenciler/toplu-ekle');
        self::assertResponseStatusCodeSame(403);
    }

    private function upload(KernelBrowser $client, string $content, string $name): \Symfony\Component\DomCrawler\Crawler
    {
        $crawler = $client->request('GET', '/kurum/ogrenciler/toplu-ekle');
        $token = (string) $crawler->filter('input[name="_token"]')->attr('value');
        $path = tempnam(sys_get_temp_dir(), 'imp');
        self::assertIsString($path);
        file_put_contents($path, $content);

        return $client->request('POST', '/kurum/ogrenciler/toplu-ekle', ['_token' => $token], ['file' => new UploadedFile($path, $name, null, null, true)]);
    }

    private function seedSection(string $ownerEmail, string $yearName, string $classroomName, GradeLevel $grade, string $section): void
    {
        $this->withKernel(function () use ($ownerEmail, $yearName, $classroomName, $grade, $section): void {
            $years = static::getContainer()->get(AcademicYearRepository::class);
            $classrooms = static::getContainer()->get(ClassroomManager::class);
            self::assertInstanceOf(AcademicYearRepository::class, $years);
            self::assertInstanceOf(ClassroomManager::class, $classrooms);
            $year = $years->findOneBy(['name' => $yearName]);
            self::assertInstanceOf(AcademicYear::class, $year);
            $classrooms->create($year, $this->user($ownerEmail), $classroomName, $grade, 'panel_create', $section, 30);
        });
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
