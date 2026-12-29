<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Dto\StudentProfileRequest;
use App\Entity\Location;
use App\Entity\User;
use App\Enum\GradeLevel;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\UserRepository;
use App\Service\StudentProfileManager;
use App\Service\UserFactory;
use App\Tests\Support\SchoolListFixtures;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class SchoolOnboardingHttpTest extends WebTestCase
{
    protected function setUp(): void
    {
        $this->purge();
    }

    protected function tearDown(): void
    {
        $this->purge();
        parent::tearDown();
    }

    public function testSchoolSearchIsForSignedInUsersAndReturnsAtMostTwentyActiveSchools(): void
    {
        $anon = static::createClient();
        $anon->request('GET', '/okullar/ara?q=G78');
        self::assertResponseRedirects('/giris');

        /** @var array<string, Location> $places */
        $places = $this->withEm(static fn (EntityManagerInterface $em): array => SchoolListFixtures::seed($em));
        $client = $this->clientFor($this->user('g78b_search@example.com', UserRole::Student));
        $client->request('GET', '/okullar/ara?district='.$places['G78 Kadıköy']->getId()->toRfc4122());
        self::assertResponseIsSuccessful();
        $payload = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame(20, $payload['limit']);
        self::assertLessThanOrEqual(20, \count($payload['schools']));
        $names = array_column($payload['schools'], 'name');
        self::assertContains('G78 Kadıköy Atatürk Ortaokulu', $names);
        self::assertNotContains('G78 Doğa Koleji Göztepe', $names);
        $first = $payload['schools'][array_search('G78 Kadıköy Atatürk Ortaokulu', $names, true)];
        self::assertSame('Devlet', $first['typeLabel']);

        $client->request('GET', '/okullar/ara?q=G78&type=ozel');
        $payload = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($payload['schools'] as $school) {
            self::assertSame('ozel', $school['type']);
        }

        $client->request('GET', '/okullar/konumlar?parent='.$places['G78 İstanbul']->getId()->toRfc4122());
        self::assertResponseIsSuccessful();
        $payload = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertContains('G78 Kadıköy', array_column($payload['locations'], 'name'));
    }

    public function testStudentFirstLoginNeedsSchoolOrSuggestionAndHighSchoolFollowsFlag(): void
    {
        /** @var array<string, Location> $places */
        $places = $this->withEm(static fn (EntityManagerInterface $em): array => SchoolListFixtures::seed($em));
        $student = $this->user('g78b_student@example.com', UserRole::Student);
        $client = $this->clientFor($student);

        $client->request('GET', '/ogrenci');
        self::assertResponseRedirects('/ogrenci/kurulum');
        $crawler = $client->request('GET', '/ogrenci/kurulum');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Hoş geldin');
        self::assertSelectorExists('input[name="grade"][value="9"][disabled]');
        self::assertSelectorTextContains('body', 'yakında');
        self::assertSelectorExists('[data-testid="school-missing"]');
        self::assertSelectorExists('.onb3-steps [aria-current="step"]');
        self::assertSelectorExists('label.onb3-grade--g5 input[name="grade"][value="5"]');
        self::assertSelectorTextContains('.onb3-locked', 'Lise (9–12)');
        $token = $this->token($crawler, '[data-testid="student-onboarding-form"]');

        $client->request('POST', '/ogrenci/kurulum', ['_token' => 'invalid', 'grade' => '6']);
        self::assertResponseStatusCodeSame(403);

        $client->request('POST', '/ogrenci/kurulum', ['_token' => $token, 'grade' => '6', 'school_mode' => 'list']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'listeden okulunu seç');

        $client->request('POST', '/ogrenci/kurulum', [
            '_token' => $token,
            'grade' => '10',
            'school_mode' => 'list',
            'school' => $places['G78 Kadıköy Atatürk Ortaokulu']->getId()->toRfc4122(),
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Lise (9–12) sınıfları yakında');

        $client->request('POST', '/ogrenci/kurulum', [
            '_token' => $token,
            'grade' => '6',
            'school_mode' => 'list',
            'district' => $places['G78 Kadıköy']->getId()->toRfc4122(),
            'school' => $places['G78 Kadıköy Atatürk Ortaokulu']->getId()->toRfc4122(),
        ]);
        self::assertResponseRedirects('/ogrenci');
        self::assertSame(
            $places['G78 Kadıköy Atatürk Ortaokulu']->getId()->toRfc4122(),
            $this->hexToUuid((string) $this->connection()->fetchOne("SELECT LOWER(HEX(sp.school_location_id)) FROM student_profiles sp JOIN users u ON u.id = sp.user_id WHERE u.email = 'g78b_student@example.com'")),
        );

        $client->request('GET', '/ogrenci/kurulum');
        self::assertResponseRedirects('/ogrenci');
    }

    public function testStudentSuggestionIsStoredAndOldFreeTextSchoolIsAskedOnce(): void
    {
        /** @var array<string, Location> $places */
        $places = $this->withEm(static fn (EntityManagerInterface $em): array => SchoolListFixtures::seed($em));
        $old = $this->user('g78b_old@example.com', UserRole::Student);
        $this->withEm(static function (EntityManagerInterface $em) use ($old): void {
            $manager = static::getContainer()->get(StudentProfileManager::class);
            self::assertInstanceOf(StudentProfileManager::class, $manager);
            $fresh = $em->find(User::class, $old->getId());
            self::assertInstanceOf(User::class, $fresh);
            $dto = new StudentProfileRequest();
            $dto->gradeLevel = GradeLevel::Grade5;
            $dto->schoolName = 'G78 Eski Serbest Okul';
            $manager->completeOnboarding($fresh, $dto);
        });

        $client = $this->clientFor($old);
        $client->request('GET', '/ogrenci');
        self::assertResponseRedirects('/ogrenci/kurulum');
        $crawler = $client->request('GET', '/ogrenci/kurulum');
        self::assertSelectorTextContains('body', 'G78 Eski Serbest Okul');

        $client->request('POST', '/ogrenci/kurulum', [
            '_token' => $this->token($crawler, '[data-testid="student-onboarding-form"]'),
            'grade' => '5',
            'school_mode' => 'suggestion',
            'province' => $places['G78 İstanbul']->getId()->toRfc4122(),
            'district' => $places['G78 Kadıköy']->getId()->toRfc4122(),
            'suggestion_name' => 'G78B Listede Olmayan Okul',
            'suggestion_type' => 'ozel',
        ]);
        self::assertResponseRedirects('/ogrenci');
        self::assertSame('bekliyor', $this->connection()->fetchOne("SELECT status FROM school_suggestions WHERE name = 'G78B Listede Olmayan Okul'"));
        self::assertSame('G78 Eski Serbest Okul', $this->connection()->fetchOne("SELECT sp.school_name FROM student_profiles sp JOIN users u ON u.id = sp.user_id WHERE u.email = 'g78b_old@example.com'"));

        $client->request('GET', '/ogrenci');
        self::assertResponseIsSuccessful();
    }

    public function testTeacherFirstLoginSavesKindSubjectsGradesAndExamTargets(): void
    {
        /** @var array<string, Location> $places */
        $places = $this->withEm(static fn (EntityManagerInterface $em): array => SchoolListFixtures::seed($em));
        $teacher = $this->user('g78b_teacher@example.com', UserRole::Teacher);
        $this->withEm(static function (EntityManagerInterface $em): void {
            if (0 === (int) $em->getConnection()->fetchOne("SELECT COUNT(*) FROM subjects WHERE status = 'active'")) {
                $em->persist(\App\Entity\Subject::create('g78b-matematik', 'G78B Matematik', 'g78b matematik', 'g78b-matematik', new \DateTimeImmutable('2026-12-22 12:00:00')));
                $em->flush();
            }
        });
        $client = $this->clientFor($teacher);

        $client->request('GET', '/calisma-alani');
        self::assertResponseRedirects('/ogretmen/profil');
        $crawler = $client->request('GET', '/ogretmen/profil');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Hoş geldiniz');
        self::assertSelectorExists('[data-testid="school-picker"]');
        self::assertSelectorExists('input[name="exam_targets[]"][value="ayt"]');
        self::assertSelectorExists('input[name="grade_levels[]"][value="12"]');

        $subjectIds = $this->connection()->fetchFirstColumn("SELECT LOWER(HEX(id)) FROM subjects WHERE status = 'active' ORDER BY name LIMIT 2");
        self::assertNotEmpty($subjectIds, 'The test database needs active subjects.');
        $subjects = array_map(fn (mixed $hex): string => $this->hexToUuid((string) $hex), $subjectIds);

        $client->request('POST', '/ogretmen/profil', [
            '_token' => $this->token($crawler, '[data-testid="teacher-onboarding-form"]'),
            'teaching_kind' => 'brans',
            'school_mode' => 'list',
            'school' => $places['G78 Moda Anadolu Lisesi']->getId()->toRfc4122(),
            'subjects' => $subjects,
            'grade_levels' => ['9', '10'],
            'exam_targets' => ['tyt', 'ayt'],
        ]);
        self::assertResponseRedirects('/calisma-alani');

        $row = $this->connection()->fetchAssociative("SELECT LOWER(HEX(tp.id)) AS id, tp.teaching_kind, tp.exam_targets FROM teacher_professional_profiles tp JOIN users u ON u.id = tp.user_id WHERE u.email = 'g78b_teacher@example.com'");
        self::assertIsArray($row);
        self::assertSame('brans', $row['teaching_kind']);
        self::assertSame(['tyt', 'ayt'], json_decode((string) $row['exam_targets'], true));
        self::assertSame(\count($subjects), (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM teacher_professional_profile_subjects WHERE teacher_professional_profile_id = ?', [\Symfony\Component\Uid\Uuid::fromString($this->hexToUuid((string) $row['id']))->toBinary()]));

        $client->request('GET', '/calisma-alani');
        self::assertResponseIsSuccessful();
        $client->request('GET', '/ogretmen/profil');
        self::assertSelectorTextContains('h1', 'Mesleki profil');
    }

    public function testStudentOnboardingCompletesWithoutSchoolWhenCatalogIsEmpty(): void
    {
        $closed = $this->closeActiveSchoolChains();
        try {
            $student = $this->user('g78b_empty@example.com', UserRole::Student);
            $client = $this->clientFor($student);

            $client->request('GET', '/ogrenci');
            self::assertResponseRedirects('/ogrenci/kurulum');
            $crawler = $client->request('GET', '/ogrenci/kurulum');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('[data-testid="school-catalog-closed"]', 'Okul listesi henüz yüklenmedi, okulunu sonra seçebilirsin.');
            self::assertSelectorNotExists('[data-testid="school-picker"]');

            $client->request('POST', '/ogrenci/kurulum', [
                '_token' => $this->token($crawler, '[data-testid="student-onboarding-form"]'),
                'grade' => '6',
            ]);
            self::assertResponseRedirects('/ogrenci');
            self::assertNull($this->connection()->fetchOne("SELECT sp.school_location_id FROM student_profiles sp JOIN users u ON u.id = sp.user_id WHERE u.email = 'g78b_empty@example.com'"));

            $client->request('GET', '/ogrenci');
            self::assertResponseIsSuccessful();
            $client->request('GET', '/ogrenci/kurulum');
            self::assertResponseRedirects('/ogrenci');

            $old = $this->user('g78b_empty_old@example.com', UserRole::Student);
            $this->withEm(static function (EntityManagerInterface $em) use ($old): void {
                $manager = static::getContainer()->get(StudentProfileManager::class);
                self::assertInstanceOf(StudentProfileManager::class, $manager);
                $fresh = $em->find(User::class, $old->getId());
                self::assertInstanceOf(User::class, $fresh);
                $dto = new StudentProfileRequest();
                $dto->gradeLevel = GradeLevel::Grade5;
                $dto->schoolName = 'G78 Eski Serbest Okul';
                $manager->completeOnboarding($fresh, $dto);
            });
            $oldClient = $this->clientFor($old);
            $oldClient->request('GET', '/ogrenci');
            self::assertResponseIsSuccessful();
        } finally {
            $this->restoreSchoolChains($closed);
        }

        /** @var array<string, Location> $places */
        $places = $this->withEm(static fn (EntityManagerInterface $em): array => SchoolListFixtures::seed($em));
        self::assertNotSame('', $places['G78 Kadıköy Atatürk Ortaokulu']->getId()->toRfc4122());
        $oldClient = $this->clientFor($this->reloadUser('g78b_empty_old@example.com'));
        $oldClient->request('GET', '/ogrenci');
        self::assertResponseRedirects('/ogrenci/kurulum');
    }

    public function testTeacherFirstLoginCompletesWithoutSchoolWhenCatalogIsEmpty(): void
    {
        $closed = $this->closeActiveSchoolChains();
        try {
            $teacher = $this->user('g78b_empty_teacher@example.com', UserRole::Teacher);
            $this->withEm(static function (EntityManagerInterface $em): void {
                if (0 === (int) $em->getConnection()->fetchOne("SELECT COUNT(*) FROM subjects WHERE status = 'active'")) {
                    $em->persist(\App\Entity\Subject::create('g78b-matematik', 'G78B Matematik', 'g78b matematik', 'g78b-matematik', new \DateTimeImmutable('2026-12-22 12:00:00')));
                    $em->flush();
                }
            });
            $client = $this->clientFor($teacher);
            $client->request('GET', '/calisma-alani');
            self::assertResponseRedirects('/ogretmen/profil');
            $crawler = $client->request('GET', '/ogretmen/profil');
            self::assertResponseIsSuccessful();
            self::assertSelectorNotExists('[data-testid="school-picker"]');

            $subjectId = $this->hexToUuid((string) $this->connection()->fetchOne("SELECT LOWER(HEX(id)) FROM subjects WHERE status = 'active' ORDER BY name LIMIT 1"));
            self::assertNotSame('', $subjectId);
            $client->request('POST', '/ogretmen/profil', [
                '_token' => $this->token($crawler, '[data-testid="teacher-onboarding-form"]'),
                'teaching_kind' => 'brans',
                'subjects' => [$subjectId],
                'grade_levels' => ['6'],
            ]);
            self::assertResponseRedirects('/calisma-alani');
            $client->request('GET', '/calisma-alani');
            self::assertResponseIsSuccessful();
        } finally {
            $this->restoreSchoolChains($closed);
        }
    }

    public function testHighSchoolIsHiddenFromHomepageAndCatalogWhileFlagIsOff(): void
    {
        $client = static::createClient();
        $client->request('GET', '/');
        self::assertResponseIsSuccessful();
        // The Lise level card stays visible, faded and marked as coming soon.
        self::assertSelectorExists('article#lise.hp-vcard--soon');
        self::assertSelectorTextContains('article#lise .hp-vcard__soon-badge', 'Yakında');
        self::assertSelectorNotExists('article#lise a');
        self::assertSelectorNotExists('[data-grade="9"]');

        $client->request('GET', '/dersler/9');
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/dersler?kademe=lise');
        self::assertResponseStatusCodeSame(404);
    }

    private function token(Crawler $crawler, string $form): string
    {
        return (string) $crawler->filter($form.' input[name="_token"]')->attr('value');
    }

    private function hexToUuid(string $hex): string
    {
        if ('' === $hex) {
            return '';
        }

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);
    }

    private function clientFor(User $user): KernelBrowser
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        $client->loginUser($user);

        return $client;
    }

    private function reloadUser(string $email): User
    {
        return $this->withEm(static function (EntityManagerInterface $em) use ($email): User {
            /** @var UserRepository $users */
            $users = static::getContainer()->get(UserRepository::class);
            $user = $users->findOneByNormalizedEmail($email);
            self::assertInstanceOf(User::class, $user);

            return $user;
        });
    }

    /**
     * @return list<string> binary ids of locations that were active
     */
    private function closeActiveSchoolChains(): array
    {
        return $this->withEm(static function (EntityManagerInterface $em): array {
            $connection = $em->getConnection();
            $ids = $connection->fetchFirstColumn('SELECT id FROM locations WHERE active = 1');
            $connection->executeStatement('UPDATE locations SET active = 0');

            return array_map(static fn (mixed $id): string => (string) $id, $ids);
        });
    }

    /**
     * @param list<string> $ids
     */
    private function restoreSchoolChains(array $ids): void
    {
        if ([] === $ids) {
            return;
        }
        $this->withEm(static function (EntityManagerInterface $em) use ($ids): void {
            $em->getConnection()->executeStatement(
                'UPDATE locations SET active = 1 WHERE id IN (?)',
                [$ids],
                [\Doctrine\DBAL\ArrayParameterType::BINARY],
            );
        });
    }

    private function user(string $email, UserRole $role): User
    {
        return $this->withEm(static function (EntityManagerInterface $em) use ($email, $role): User {
            /** @var UserFactory $factory */
            $factory = static::getContainer()->get(UserFactory::class);
            $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', 'G78B', 'Kullanıcı', $role);
            $user->markEmailVerified(new \DateTimeImmutable('2026-01-01 00:00:00'));
            $user->transitionTo(UserStatus::Active);
            /** @var UserRepository $users */
            $users = static::getContainer()->get(UserRepository::class);
            $users->save($user);

            return $user;
        });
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
            $connection->executeStatement("DELETE FROM school_suggestions WHERE name LIKE 'G78%'");
            $ids = $connection->fetchFirstColumn("SELECT id FROM users WHERE email LIKE 'g78b\\_%'");
            if ([] !== $ids) {
                $connection->executeStatement('DELETE FROM teacher_professional_profile_subjects WHERE teacher_professional_profile_id IN (SELECT id FROM teacher_professional_profiles WHERE user_id IN (?))', [$ids], [\Doctrine\DBAL\ArrayParameterType::BINARY]);
                foreach (['student_profiles', 'teacher_professional_profiles'] as $table) {
                    $connection->executeStatement('DELETE FROM '.$table.' WHERE user_id IN (?)', [$ids], [\Doctrine\DBAL\ArrayParameterType::BINARY]);
                }
                $connection->executeStatement("DELETE FROM users WHERE email LIKE 'g78b\\_%'");
            }
            $connection->executeStatement("DELETE FROM teacher_professional_profile_subjects WHERE subject_id IN (SELECT id FROM subjects WHERE code = 'g78b-matematik') AND teacher_professional_profile_id NOT IN (SELECT id FROM teacher_professional_profiles)");
            $connection->executeStatement("DELETE FROM subjects WHERE code = 'g78b-matematik' AND id NOT IN (SELECT subject_id FROM teacher_professional_profiles) AND id NOT IN (SELECT subject_id FROM teacher_professional_profile_subjects)");
            $connection->executeStatement("DELETE FROM locations WHERE level = 'school' AND name LIKE 'G78 %'");
            $connection->executeStatement("DELETE d FROM locations d WHERE d.level = 'district' AND d.name LIKE 'G78 %' AND NOT EXISTS (SELECT 1 FROM (SELECT parent_id FROM locations) c WHERE c.parent_id = d.id)");
            $connection->executeStatement("DELETE FROM locations WHERE level = 'province' AND name LIKE 'G78 %' AND NOT EXISTS (SELECT 1 FROM (SELECT parent_id FROM locations) c WHERE c.parent_id = locations.id)");
        });
    }
}
