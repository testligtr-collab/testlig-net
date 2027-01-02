<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Entity\Institution;
use App\Entity\Location;
use App\Entity\SchoolSuggestion;
use App\Entity\StudentProfile;
use App\Entity\User;
use App\Enum\GradeLevel;
use App\Enum\InstitutionType;
use App\Enum\SchoolSuggestionStatus;
use App\Enum\SchoolType;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\UserRepository;
use App\School\SchoolSpreadsheet;
use App\Service\UserFactory;
use App\Tests\Support\SchoolListFixtures;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class AdminSchoolListHttpTest extends WebTestCase
{
    private const PATH = '/yonetim/okul-listesi';

    protected function setUp(): void
    {
        $this->purge();
    }

    protected function tearDown(): void
    {
        $this->purge();
        parent::tearDown();
    }

    public function testOnlySuperAdminSeesTheSchoolList(): void
    {
        $this->withEm(static function (EntityManagerInterface $em): void {
            SchoolListFixtures::seed($em);
        });

        foreach ([UserRole::Admin, UserRole::Moderator, UserRole::Teacher, UserRole::Student] as $role) {
            $client = $this->clientFor($this->user('g78_'.strtolower(substr($role->value, 5)).'@example.com', $role));
            $client->request('GET', self::PATH);
            self::assertResponseStatusCodeSame(403, $role->value);
            $client->request('GET', self::PATH.'/sablon');
            self::assertResponseStatusCodeSame(403, $role->value);
            $client->request('POST', self::PATH.'/yeni', ['name' => 'G78 Yetkisiz']);
            self::assertResponseStatusCodeSame(403, $role->value);
        }

        self::ensureKernelShutdown();
        $anon = static::createClient();
        $anon->request('GET', self::PATH);
        self::assertResponseRedirects('/giris');

        $client = $this->clientFor($this->user('g78_sa_view@example.com', UserRole::SuperAdmin));
        $crawler = $client->request('GET', self::PATH);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Okul listesi');
        self::assertSelectorTextContains('[data-testid="school-tree"]', 'G78 İstanbul');
        self::assertSelectorTextContains('[data-testid="school-tree"]', 'G78 Kadıköy');
        self::assertSelectorTextContains('body', 'G78 Kadıköy Atatürk Ortaokulu');
        self::assertSelectorTextContains('body', 'MEB kodu G78-751234');
        self::assertSelectorExists('.admin-school-type--devlet');
        self::assertSelectorExists('.admin-school-type--ozel');
        self::assertSelectorTextContains('body', 'Kurumla eşleştir');
        self::assertGreaterThan(0, $crawler->filter('.admin-nav a:contains("Okul listesi"), nav a:contains("Okul listesi")')->count() + $crawler->filter('a[href="/yonetim/okul-listesi"]')->count());

        $client->request('GET', self::PATH.'?type=ozel&q=G78');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'G78 Doğa Koleji Göztepe');
        self::assertSelectorTextNotContains('[data-testid="school-row"]', 'G78 Kadıköy Atatürk Ortaokulu');

        $client->request('GET', self::PATH.'?stage=lise&q=G78');
        self::assertSelectorTextContains('body', 'G78 Moda Anadolu Lisesi');
        self::assertStringNotContainsString('G78 Fenerbahçe İlkokulu', (string) $client->getResponse()->getContent());
    }

    public function testSuperAdminAddsEditsAndDeactivatesASchoolWithCsrf(): void
    {
        /** @var array<string, Location> $places */
        $places = $this->withEm(static fn (EntityManagerInterface $em): array => SchoolListFixtures::seed($em));
        $district = $places['G78 Kadıköy']->getId()->toRfc4122();
        $client = $this->clientFor($this->user('g78_sa_crud@example.com', UserRole::SuperAdmin));

        $client->request('POST', self::PATH.'/yeni', ['district' => $district, 'name' => 'G78 Yeni Okul']);
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', self::PATH.'/yeni', ['_token' => 'wrong', 'district' => $district, 'name' => 'G78 Yeni Okul']);
        self::assertResponseStatusCodeSame(403);

        $crawler = $client->request('GET', self::PATH.'/yeni?district='.$district);
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('[data-testid="school-form"]')->form([
            'name' => 'G78 Yeni Okul',
            'type' => 'ozel',
            'meb_code' => 'G78-111',
            'stages' => ['ilkokul', 'ortaokul'],
        ]);
        $client->submit($form);
        self::assertResponseRedirects();

        $row = $this->schoolRow('G78 Yeni Okul');
        self::assertSame('ozel', $row['school_type']);
        self::assertSame('G78-111', $row['meb_code']);
        self::assertSame(['ilkokul', 'ortaokul'], json_decode((string) $row['stages'], true));
        self::assertSame(1, (int) $row['active']);
        $id = $row['id'];

        $crawler = $client->request('GET', self::PATH.'/'.$id.'/duzenle');
        self::assertResponseIsSuccessful();
        $client->submit($crawler->filter('[data-testid="school-form"]')->form([
            'name' => 'G78 Yeni Okul Güncel',
            'type' => 'devlet',
            'meb_code' => 'G78-751234',
        ]));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'başka bir okulda kullanılıyor');
        self::assertSame('G78 Yeni Okul', $this->schoolRow('G78 Yeni Okul')['name']);

        $crawler = $client->request('GET', self::PATH.'/'.$id.'/duzenle');
        $client->submit($crawler->filter('[data-testid="school-form"]')->form([
            'name' => 'G78 Yeni Okul Güncel',
            'type' => 'devlet',
            'meb_code' => 'G78-112',
        ]));
        self::assertResponseRedirects();
        $row = $this->schoolRow('G78 Yeni Okul Güncel');
        self::assertSame('devlet', $row['school_type']);
        self::assertSame('G78-112', $row['meb_code']);

        $crawler = $client->request('GET', self::PATH.'?q=G78+Yeni');
        $token = $crawler->filter('form[action="'.self::PATH.'/'.$id.'/durum"] input[name="_token"]')->attr('value');
        $client->request('POST', self::PATH.'/'.$id.'/durum', ['_token' => $token, 'active' => '0']);
        self::assertResponseRedirects();
        self::assertSame(0, (int) $this->schoolRow('G78 Yeni Okul Güncel')['active']);

        self::assertGreaterThanOrEqual(3, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM security_audit_events WHERE action = 'school_list_changed'"));
    }

    public function testSuggestionApprovalMergeAndRejectionLinkTheSuggesterProfile(): void
    {
        /** @var array<string, Location> $places */
        $places = $this->withEm(static fn (EntityManagerInterface $em): array => SchoolListFixtures::seed($em));
        $student = $this->user('g78_student@example.com', UserRole::Student);
        $student2 = $this->user('g78_student2@example.com', UserRole::Student);
        $student3 = $this->user('g78_student3@example.com', UserRole::Student);

        $ids = $this->withEm(static function (EntityManagerInterface $em) use ($places, $student, $student2, $student3): array {
            $now = new \DateTimeImmutable();
            $user = static function (User $u) use ($em): User {
                $found = $em->find(User::class, $u->getId());
                self::assertInstanceOf(User::class, $found);

                return $found;
            };
            foreach ([$student, $student2, $student3] as $u) {
                $profile = StudentProfile::createForStudent($user($u), GradeLevel::Grade6, $now);
                $profile->applyProfileDetails(GradeLevel::Grade6, 'Eski serbest okul adı', null, null, $now, true);
                $em->persist($profile);
            }
            $province = $em->find(Location::class, $places['G78 İstanbul']->getId());
            $district = $em->find(Location::class, $places['G78 Kadıköy']->getId());
            self::assertInstanceOf(Location::class, $province);
            self::assertInstanceOf(Location::class, $district);
            $approve = SchoolSuggestion::create($user($student), $province, $district, 'G78 Yeni Nesil Eğitim Kurumları', SchoolType::Ozel, $now);
            $merge = SchoolSuggestion::create($user($student2), $province, $district, 'G78 Kadıköy Bilim Ortaokulu', SchoolType::Devlet, $now);
            $reject = SchoolSuggestion::create($user($student3), $province, $district, 'G78 Atatürk Ortaokulu', null, $now);
            $em->persist($approve);
            $em->persist($merge);
            $em->persist($reject);
            $em->flush();

            return [
                'approve' => $approve->getId()->toRfc4122(),
                'merge' => $merge->getId()->toRfc4122(),
                'reject' => $reject->getId()->toRfc4122(),
            ];
        });

        $client = $this->clientFor($this->user('g78_sa_sugg@example.com', UserRole::SuperAdmin));
        $crawler = $client->request('GET', self::PATH);
        self::assertSelectorTextContains('[data-testid="school-suggestions"]', 'Onay bekleyen okul önerileri');
        self::assertSelectorTextContains('[data-testid="school-suggestions"]', 'Onayla ve ekle');
        self::assertSelectorTextContains('[data-testid="school-suggestions"]', 'Var olanla birleştir');
        self::assertSelectorTextContains('[data-testid="school-suggestions"]', 'Reddet');

        $token = static fn (string $id): string => (string) $crawler->filter('form[action="'.self::PATH.'/oneriler/'.$id.'/karar"] input[name="_token"]')->first()->attr('value');

        $client->request('POST', self::PATH.'/oneriler/'.$ids['approve'].'/karar', ['decision' => 'approve']);
        self::assertResponseStatusCodeSame(403);

        $client->request('POST', self::PATH.'/oneriler/'.$ids['approve'].'/karar', ['_token' => $token($ids['approve']), 'decision' => 'approve']);
        self::assertResponseRedirects(self::PATH);
        $created = $this->schoolRow('G78 Yeni Nesil Eğitim Kurumları');
        self::assertSame('ozel', $created['school_type']);
        self::assertSame('onaylandi', $this->suggestionStatus($ids['approve']));
        self::assertSame($created['id'], $this->studentSchool('g78_student@example.com'));
        self::assertSame('Eski serbest okul adı', $this->connection()->fetchOne("SELECT sp.school_name FROM student_profiles sp JOIN users u ON u.id = sp.user_id WHERE u.email = 'g78_student@example.com'"));

        $target = $places['G78 Kadıköy Atatürk Ortaokulu']->getId()->toRfc4122();
        $client->request('POST', self::PATH.'/oneriler/'.$ids['merge'].'/karar', ['_token' => $token($ids['merge']), 'decision' => 'merge', 'school' => $places['G78 Doğa Koleji Göztepe']->getId()->toRfc4122()]);
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'aynı ilçedeki');
        self::assertSame('bekliyor', $this->suggestionStatus($ids['merge']));

        $client->request('POST', self::PATH.'/oneriler/'.$ids['merge'].'/karar', ['_token' => $token($ids['merge']), 'decision' => 'merge', 'school' => $target]);
        self::assertResponseRedirects(self::PATH);
        self::assertSame('birlestirildi', $this->suggestionStatus($ids['merge']));
        self::assertSame($target, $this->studentSchool('g78_student2@example.com'));

        $client->request('POST', self::PATH.'/oneriler/'.$ids['reject'].'/karar', ['_token' => $token($ids['reject']), 'decision' => 'reject']);
        self::assertResponseRedirects(self::PATH);
        self::assertSame('reddedildi', $this->suggestionStatus($ids['reject']));
        self::assertNull($this->studentSchool('g78_student3@example.com'));

        $client->request('POST', self::PATH.'/oneriler/'.$ids['reject'].'/karar', ['_token' => $token($ids['reject']), 'decision' => 'approve']);
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'daha önce sonuçlandırılmış');
        self::assertSame(SchoolSuggestionStatus::Reddedildi->value, $this->suggestionStatus($ids['reject']));
    }

    public function testCsvAndExcelUploadUpdateByMebCodeAndReportBadRows(): void
    {
        $this->withEm(static function (EntityManagerInterface $em): void {
            SchoolListFixtures::seed($em);
        });
        $client = $this->clientFor($this->user('g78_sa_import@example.com', UserRole::SuperAdmin));

        $csv = tempnam(sys_get_temp_dir(), 'g78').'.csv';
        file_put_contents($csv, "\xEF\xBB\xBF".implode("\n", [
            'İl;İlçe;Okul adı;Tür;Kademe;MEB kodu',
            'G78 İstanbul;G78 Kadıköy;G78 Kadıköy Atatürk Ortaokulu Yeni Ad;Devlet;Ortaokul;G78-751234',
            'G78 İzmir;G78 Konak;G78 Konak İlkokulu;Devlet;İlkokul;G78-350001',
            'G78 İzmir;G78 Konak;G78 Kodsuz Okul;Özel;;',
            'G78 İzmir;G78 Konak;G78 Hatalı Tür;Vakıf;İlkokul;G78-350002',
            'G78 İzmir;;G78 İlçesiz;Devlet;İlkokul;G78-350003',
            'G78 İzmir;G78 Konak;G78 Hatalı Kademe;Devlet;Üniversite;G78-350004',
        ]));

        $client->request('GET', self::PATH.'/yukle');
        self::assertResponseIsSuccessful();
        $client->request('POST', self::PATH.'/yukle', ['_token' => 'invalid'], ['file' => new UploadedFile($csv, 'okullar.csv', 'text/csv', null, true)]);
        self::assertResponseStatusCodeSame(403);

        $crawler = $client->request('GET', self::PATH.'/yukle');
        $token = $crawler->filter('[data-testid="school-import-form"] input[name="_token"]')->attr('value');
        $client->request('POST', self::PATH.'/yukle', ['_token' => $token], ['file' => new UploadedFile($csv, 'okullar.csv', 'text/csv', null, true)]);
        self::assertResponseRedirects(self::PATH);
        $client->followRedirect();
        self::assertSelectorTextContains('[data-testid="school-import-result"]', '2 okul eklendi, 1 okul güncellendi, 3 satır hatalı');
        self::assertSelectorTextContains('[data-testid="school-import-result"]', 'Tür "Vakıf" geçersiz');
        self::assertSelectorTextContains('[data-testid="school-import-result"]', 'İlçe boş.');

        self::assertSame('G78 Kadıköy Atatürk Ortaokulu Yeni Ad', $this->connection()->fetchOne("SELECT name FROM locations WHERE meb_code = 'G78-751234'"));
        self::assertSame(1, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM locations WHERE name = 'G78 İzmir' AND level = 'province'"));
        self::assertSame('ozel', $this->schoolRow('G78 Kodsuz Okul')['school_type']);
        self::assertSame(0, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM locations WHERE name IN ('G78 Hatalı Tür', 'G78 İlçesiz', 'G78 Hatalı Kademe')"));
        @unlink($csv);

        if (class_exists(\ZipArchive::class)) {
            $xlsx = tempnam(sys_get_temp_dir(), 'g78').'.xlsx';
            $spreadsheet = static::getContainer()->get(SchoolSpreadsheet::class);
            self::assertInstanceOf(SchoolSpreadsheet::class, $spreadsheet);
            file_put_contents($xlsx, $spreadsheet->xlsxTemplate());

            $rows = $spreadsheet->read($xlsx, 'sablon.xlsx');
            self::assertSame(SchoolSpreadsheet::HEADERS, $rows[0]);
            self::assertSame(['İstanbul', 'Kadıköy', 'Kadıköy Atatürk Ortaokulu', 'Devlet', 'Ortaokul', '751234'], $rows[1]);

            $crawler = $client->request('GET', self::PATH.'/yukle');
            $token = $crawler->filter('[data-testid="school-import-form"] input[name="_token"]')->attr('value');
            $client->request('POST', self::PATH.'/yukle', ['_token' => $token], ['file' => new UploadedFile($xlsx, 'sablon.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true)]);
            self::assertResponseRedirects(self::PATH);
            self::assertSame(1, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM locations WHERE meb_code = '751234' AND name = 'Kadıköy Atatürk Ortaokulu'"));
            @unlink($xlsx);
        }

        $response = $client->request('GET', self::PATH.'/sablon?format=csv');
        unset($response);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('İl;İlçe;Okul adı;Tür;Kademe;MEB kodu', (string) $client->getResponse()->getContent());

        $client->request('GET', self::PATH.'/sablon?format=xlsx');
        self::assertResponseIsSuccessful();
        if (class_exists(\ZipArchive::class)) {
            self::assertResponseHeaderSame('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        }
    }

    public function testSuperAdminLinksAndUnlinksASchoolAndAnInstitution(): void
    {
        $this->withEm(static function (EntityManagerInterface $em): void {
            SchoolListFixtures::seed($em);
            $now = new \DateTimeImmutable('2026-12-31 10:00:00');
            $em->persist(Institution::create(SchoolListFixtures::SCHOOL_NAME, 'g78 kadıköy atatürk ortaokulu', 'g78-kadikoy-ataturk', InstitutionType::School, $now));
            $em->persist(Institution::create('G78 Başka Kurs', 'g78 başka kurs', 'g78-baska-kurs', InstitutionType::CourseCenter, $now));
            $em->flush();
        });
        $school = $this->schoolRow(SchoolListFixtures::SCHOOL_NAME);
        $institutionId = $this->institutionId(SchoolListFixtures::SCHOOL_NAME);
        $otherId = $this->institutionId('G78 Başka Kurs');

        $client = $this->clientFor($this->user('g78_sa_link@example.com', UserRole::SuperAdmin));

        $crawler = $client->request('GET', self::PATH.'?q=G78 Kadıköy Atatürk&kurum=oneri');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="school-row"]', 'Öneri: '.SchoolListFixtures::SCHOOL_NAME);
        $form = $crawler->filter('[data-testid="school-row"] form[action$="/kurum"]')->form();
        $client->submit($form);
        self::assertResponseRedirects();
        self::assertSame($institutionId, $this->linkedInstitution($school['id']));

        $client->request('GET', self::PATH.'?q=G78 Kadıköy Atatürk&kurum=bagli');
        self::assertSelectorTextContains('[data-testid="school-linked-institution"]', SchoolListFixtures::SCHOOL_NAME);

        // Aynı okulu ikinci bir kuruma bağlamak reddedilir.
        $client->request('GET', self::PATH.'/'.$school['id'].'/kurum-eslestir?q=G78 Başka');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="school-institution-pick"]', 'zaten');
        $client->request('POST', self::PATH.'/'.$school['id'].'/kurum', [
            '_token' => $this->csrf($client, 'school_institution_link_'.$school['id']),
            'institution' => $otherId,
        ]);
        self::assertResponseRedirects();
        self::assertSame($institutionId, $this->linkedInstitution($school['id']));

        $client->request('GET', '/yonetim/kurumlar/'.$institutionId);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="institution-school-link"]', 'MEB kodu G78-751234');

        $client->request('POST', self::PATH.'/kurum/'.$institutionId.'/kaldir', [
            '_token' => $this->csrf($client, 'school_institution_unlink_'.$institutionId),
            'return_to' => 'institution',
        ]);
        self::assertResponseRedirects('/yonetim/kurumlar/'.$institutionId);
        self::assertNull($this->linkedInstitution($school['id']));

        $client->request('GET', self::PATH.'/kurum/'.$otherId.'/okul-sec?q=G78 Kadıköy Atatürk');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="institution-school-pick"]', 'Bu okulla eşleştir');

        $client->request('POST', self::PATH.'/'.$school['id'].'/kurum', ['_token' => 'yanlis', 'institution' => $otherId]);
        self::assertResponseStatusCodeSame(403);

        $admin = $this->clientFor($this->user('g78_admin_link@example.com', UserRole::Admin));
        $admin->request('GET', self::PATH.'/'.$school['id'].'/kurum-eslestir');
        self::assertResponseStatusCodeSame(403);
    }

    private function institutionId(string $name): string
    {
        $hex = (string) $this->connection()->fetchOne('SELECT LOWER(HEX(id)) FROM institutions WHERE name = ?', [$name]);

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);
    }

    private function linkedInstitution(string $schoolId): ?string
    {
        $hex = $this->connection()->fetchOne('SELECT LOWER(HEX(id)) FROM institutions WHERE school_location_id = ?', [\Symfony\Component\Uid\Uuid::fromString($schoolId)->toBinary()]);
        if (!\is_string($hex) || '' === $hex) {
            return null;
        }

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);
    }

    private function csrf(KernelBrowser $client, string $id): string
    {
        $session = $client->getRequest()->getSession();
        $stack = $client->getContainer()->get('request_stack');
        self::assertInstanceOf(\Symfony\Component\HttpFoundation\RequestStack::class, $stack);
        $stack->push($client->getRequest());
        try {
            $tokens = $client->getContainer()->get('security.csrf.token_manager');
            self::assertInstanceOf(\Symfony\Component\Security\Csrf\CsrfTokenManagerInterface::class, $tokens);
            $token = $tokens->getToken($id)->getValue();
        } finally {
            $stack->pop();
        }
        $session->save();

        return $token;
    }

    private function clientFor(User $user): KernelBrowser
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        $client->loginUser($user);

        return $client;
    }

    private function user(string $email, UserRole $role): User
    {
        return $this->withEm(static function (EntityManagerInterface $em) use ($email, $role): User {
            /** @var UserFactory $factory */
            $factory = static::getContainer()->get(UserFactory::class);
            $initial = $role->isPrivilegedBootstrapRole() ? UserRole::Teacher : $role;
            $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', 'G78', 'Kullanıcı', $initial);
            $user->markEmailVerified(new \DateTimeImmutable('2026-01-01 00:00:00'));
            $user->transitionTo(UserStatus::Active);
            if ($initial !== $role) {
                $user->addGlobalRole($role);
            }
            /** @var UserRepository $users */
            $users = static::getContainer()->get(UserRepository::class);
            $users->save($user);

            return $user;
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function schoolRow(string $name): array
    {
        $row = $this->connection()->fetchAssociative("SELECT LOWER(HEX(id)) AS hex, name, school_type, meb_code, stages, active FROM locations WHERE name = ? AND level = 'school'", [$name]);
        self::assertIsArray($row, $name);
        $hex = (string) $row['hex'];
        $row['id'] = substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);

        return $row;
    }

    private function suggestionStatus(string $id): string
    {
        return (string) $this->connection()->fetchOne('SELECT status FROM school_suggestions WHERE id = ?', [\Symfony\Component\Uid\Uuid::fromString($id)->toBinary()]);
    }

    private function studentSchool(string $email): ?string
    {
        $hex = $this->connection()->fetchOne('SELECT LOWER(HEX(sp.school_location_id)) FROM student_profiles sp JOIN users u ON u.id = sp.user_id WHERE u.email = ?', [$email]);
        if (!\is_string($hex) || '' === $hex) {
            return null;
        }

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);
    }

    private function connection(): \Doctrine\DBAL\Connection
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em->getConnection();
    }

    private function withEm(callable $callback): mixed
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        try {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);

            return $callback($em);
        } finally {
            self::ensureKernelShutdown();
        }
    }

    private function purge(): void
    {
        $this->withEm(static function (EntityManagerInterface $em): void {
            $connection = $em->getConnection();
            $connection->executeStatement("DELETE FROM school_suggestions WHERE name LIKE 'G78 %'");
            $connection->executeStatement("DELETE FROM institutions WHERE name LIKE 'G78 %'");
            $ids = $connection->fetchFirstColumn("SELECT id FROM users WHERE email LIKE 'g78\\_%'");
            if ([] !== $ids) {
                foreach (['student_profiles', 'teacher_professional_profiles'] as $table) {
                    $connection->executeStatement('DELETE FROM '.$table.' WHERE user_id IN (?)', [$ids], [ArrayParameterType::BINARY]);
                }
                $connection->executeStatement('DELETE FROM security_audit_events WHERE actor_user_id IN (?) OR subject_user_id IN (?)', [$ids, $ids], [ArrayParameterType::BINARY, ArrayParameterType::BINARY]);
                $connection->executeStatement("DELETE FROM users WHERE email LIKE 'g78\\_%'");
            }
            $connection->executeStatement("DELETE FROM locations WHERE level = 'school' AND (name LIKE 'G78 %' OR meb_code IN ('751234', '990017') OR name IN ('Kadıköy Atatürk Ortaokulu', 'Doğa Koleji Göztepe'))");
            $connection->executeStatement("DELETE FROM school_suggestions WHERE name LIKE 'G78 %'");
            $districtIds = $connection->fetchFirstColumn("SELECT d.id FROM locations d WHERE d.level = 'district' AND (d.name LIKE 'G78 %' OR d.parent_id IN (SELECT id FROM (SELECT id FROM locations WHERE level = 'province' AND name IN ('İstanbul')) x)) AND NOT EXISTS (SELECT 1 FROM locations c WHERE c.parent_id = d.id) AND d.name IN ('G78 Kadıköy', 'G78 Üsküdar', 'G78 Çankaya', 'G78 Konak', 'Kadıköy')");
            if ([] !== $districtIds) {
                $connection->executeStatement('DELETE FROM locations WHERE id IN (?)', [$districtIds], [ArrayParameterType::BINARY]);
            }
            $connection->executeStatement("DELETE FROM locations WHERE level = 'province' AND name IN ('G78 İstanbul', 'G78 Ankara', 'G78 İzmir') AND NOT EXISTS (SELECT 1 FROM (SELECT parent_id FROM locations) c WHERE c.parent_id = locations.id)");
            $connection->executeStatement("DELETE FROM locations WHERE level = 'province' AND name = 'İstanbul' AND NOT EXISTS (SELECT 1 FROM (SELECT parent_id FROM locations) c WHERE c.parent_id = locations.id)");
        });
    }
}
