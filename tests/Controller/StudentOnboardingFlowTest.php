<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Dto\StudentProfileRequest;
use App\Entity\StudentProfile;
use App\Entity\User;
use App\Enum\GradeLevel;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\StudentProfileRepository;
use App\Repository\UserRepository;
use App\Service\StudentProfileManager;
use App\Service\UserAccountLifecycle;
use App\Service\UserFactory;
use App\Tests\Support\SchoolListFixtures;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class StudentOnboardingFlowTest extends WebTestCase
{
    public function testStudentFirstLoginRedirectsToOnboarding(): void
    {
        $client = static::createClient();
        $this->createActiveUser('first-login@example.com', UserRole::Student);

        $crawler = $client->request('GET', '/giris');
        $client->submit($crawler->selectButton('Giriş yap')->form([
            '_username' => 'first-login@example.com',
            '_password' => 'Guclu-Parola-123!',
        ]));
        self::assertResponseRedirects('/ogrenci/kurulum');
        $client->followRedirect();
        self::assertSelectorTextContains('h1', 'Hoş geldin Ayşe');
    }

    public function testCompletedOnboardingGoesToDashboardAndSkipsSetup(): void
    {
        $user = $this->createActiveUser('done@example.com', UserRole::Student);
        $this->completeOnboarding($user, GradeLevel::Grade5);

        $client = static::createClient();
        $crawler = $client->request('GET', '/giris');
        $client->submit($crawler->selectButton('Giriş yap')->form([
            '_username' => 'done@example.com',
            '_password' => 'Guclu-Parola-123!',
        ]));
        self::assertResponseRedirects('/ogrenci');
        $client->followRedirect();
        self::assertSelectorTextContains('h1', 'Merhaba Ayşe');
        self::assertSelectorTextContains('body', '5. sınıf');
        self::assertSelectorTextContains('body', 'Şu anda devam eden bir testin yok.');
        self::assertSelectorExists('a[href="/ogrenci/dersler"]');
        self::assertSelectorExists('a[href="/ogrenci/testler"]');
        self::assertSelectorNotExists('a[href*="/coz"]');
        self::assertStringNotContainsString('Yakında', (string) $client->getResponse()->getContent());
        // Yeni öğrencinin haftalık ortalaması uydurulmaz: sonuç yoksa "—" görünür.
        self::assertSelectorTextContains('[data-section="achievements"]', 'bu hafta sonuç yok');
        self::assertSelectorNotExists('body:contains("rozet")');
        self::assertSelectorExists('a[href="/ogrenci"][aria-current="page"]');
        self::assertSelectorExists('a[href="/ogrenci/dersler"]');
        self::assertSelectorExists('a[href="/ogrenci/testler"]');
        self::assertSelectorExists('a[href="/ogrenci/testler/gecmisim"]');
        self::assertSelectorExists('a[href="/ogrenci/profil"]');
        self::assertSelectorExists('a[href="/hesabim"]');
        self::assertSelectorExists('form[action="/cikis"] input[name="_csrf_token"]');

        $client->request('GET', '/ogrenci/kurulum');
        self::assertResponseRedirects('/ogrenci');
    }

    public function testOnboardingAcceptsGradeBoundsAndRequiresSchool(): void
    {
        $places = $this->schoolPlaces();
        $client = static::createClient();
        $this->loginStudent($client, 'bounds@example.com');

        $crawler = $client->request('GET', '/ogrenci/kurulum');
        $client->request('POST', '/ogrenci/kurulum', [
            '_token' => $this->onboardingToken($crawler),
            'grade' => (string) GradeLevel::Grade1->value,
            'school_mode' => 'list',
        ]);
        self::assertResponseStatusCodeSame(422);

        $client->request('POST', '/ogrenci/kurulum', [
            '_token' => $this->onboardingToken($crawler),
            'grade' => (string) GradeLevel::Grade1->value,
            'school_mode' => 'list',
            'school' => $places['school'],
        ]);
        self::assertResponseRedirects('/ogrenci');

        // high_school is off by default: grade 12 cannot be chosen.
        $client = static::createClient();
        $this->loginStudent($client, 'bounds12@example.com');
        $crawler = $client->request('GET', '/ogrenci/kurulum');
        self::assertSelectorExists('input[name="grade"][value="12"][disabled]');
        $client->request('POST', '/ogrenci/kurulum', [
            '_token' => $this->onboardingToken($crawler),
            'grade' => (string) GradeLevel::Grade12->value,
            'school_mode' => 'list',
            'school' => $places['school'],
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Lise (9–12) sınıfları yakında');
    }

    public function testInvalidGradeLevelsRejected(): void
    {
        $client = static::createClient();
        $this->loginStudent($client, 'bad-grade@example.com');

        foreach (['0', '13'] as $invalid) {
            $crawler = $client->request('GET', '/ogrenci/kurulum');
            $client->request('POST', '/ogrenci/kurulum', [
                '_token' => $this->onboardingToken($crawler),
                'grade' => $invalid,
            ]);
            self::assertTrue(
                $client->getResponse()->isSuccessful() || 422 === $client->getResponse()->getStatusCode(),
                'Invalid grade should not complete onboarding.',
            );
            self::assertSelectorExists('[data-testid="student-onboarding-form"]');
            /** @var StudentProfileRepository $profiles */
            $profiles = static::getContainer()->get(StudentProfileRepository::class);
            /** @var UserRepository $users */
            $users = static::getContainer()->get(UserRepository::class);
            $user = $users->findOneByNormalizedEmail('bad-grade@example.com');
            self::assertInstanceOf(User::class, $user);
            self::assertNull($profiles->findOneByUser($user));
        }
    }

    public function testTooLongSuggestionNameRejected(): void
    {
        $places = $this->schoolPlaces();
        $client = static::createClient();
        $this->loginStudent($client, 'toolong@example.com');

        $crawler = $client->request('GET', '/ogrenci/kurulum');
        $client->request('POST', '/ogrenci/kurulum', [
            '_token' => $this->onboardingToken($crawler),
            'grade' => (string) GradeLevel::Grade3->value,
            'school_mode' => 'suggestion',
            'province' => $places['province'],
            'district' => $places['district'],
            'suggestion_name' => str_repeat('a', 161),
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('.onboarding-alert');

        /** @var UserRepository $users */
        $users = static::getContainer()->get(UserRepository::class);
        $user = $users->findOneByNormalizedEmail('toolong@example.com');
        self::assertInstanceOf(User::class, $user);
        /** @var StudentProfileRepository $profiles */
        $profiles = static::getContainer()->get(StudentProfileRepository::class);
        self::assertNull($profiles->findOneByUser($user));
    }

    public function testDoubleSubmitDoesNotCreateSecondProfile(): void
    {
        $client = static::createClient();
        $user = $this->loginStudent($client, 'double@example.com');

        $places = $this->schoolPlaces();
        $crawler = $client->request('GET', '/ogrenci/kurulum');
        $client->request('POST', '/ogrenci/kurulum', [
            '_token' => $this->onboardingToken($crawler),
            'grade' => (string) GradeLevel::Grade4->value,
            'school_mode' => 'list',
            'school' => $places['school'],
        ]);
        self::assertResponseRedirects('/ogrenci');

        $client->request('GET', '/ogrenci/kurulum');
        self::assertResponseRedirects('/ogrenci');

        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $count = (int) $em->createQueryBuilder()
            ->select('COUNT(p.id)')
            ->from(StudentProfile::class, 'p')
            ->andWhere('IDENTITY(p.user) = :uid')
            ->setParameter('uid', $user->getId(), 'uuid')
            ->getQuery()
            ->getSingleScalarResult();
        self::assertSame(1, $count);
    }

    public function testAnonymousAndNonStudentBlocked(): void
    {
        $client = static::createClient();
        $client->request('GET', '/ogrenci');
        self::assertResponseRedirects('/giris');

        $client->request('GET', '/ogrenci/kurulum');
        self::assertResponseRedirects('/giris');

        $this->createActiveUser('parent@example.com', UserRole::Parent);
        // Fresh client so anonymous /ogrenci* visits do not leave a student target_path.
        $client = static::createClient();
        $crawler = $client->request('GET', '/giris');
        $client->submit($crawler->selectButton('Giriş yap')->form([
            '_username' => 'parent@example.com',
            '_password' => 'Guclu-Parola-123!',
        ]));
        self::assertResponseRedirects('/veli');

        $client->request('GET', '/ogrenci');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/ogrenci/kurulum');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/ogrenci/profil');
        self::assertResponseStatusCodeSame(403);
    }

    public function testStudentCannotMutateAnotherStudentsProfile(): void
    {
        $client = static::createClient();
        $owner = $this->createActiveUser('owner@example.com', UserRole::Student);
        $this->completeOnboarding($owner, GradeLevel::Grade6, schoolName: 'Sahip Okulu');
        $this->assignFixtureSchool($owner);

        $intruder = $this->createActiveUser('intruder@example.com', UserRole::Student);
        $this->completeOnboarding($intruder, GradeLevel::Grade7, schoolName: 'İzinsiz Okul');
        $this->assignFixtureSchool($intruder);

        $crawler = $client->request('GET', '/giris');
        $client->submit($crawler->selectButton('Giriş yap')->form([
            '_username' => 'intruder@example.com',
            '_password' => 'Guclu-Parola-123!',
        ]));
        $client->followRedirect();

        $crawler = $client->request('GET', '/ogrenci/profil');
        self::assertSelectorExists('input[name="student_profile[schoolName]"]');
        $schoolInput = $crawler->filter('input[name="student_profile[schoolName]"]');
        self::assertSame('İzinsiz Okul', $schoolInput->attr('value'));

        $client->submit($crawler->selectButton('Kaydet')->form([
            'student_profile[gradeLevel]' => (string) GradeLevel::Grade8->value,
            'student_profile[schoolName]' => 'Hack Okulu',
        ]));
        self::assertResponseRedirects('/ogrenci/profil');

        /** @var StudentProfileRepository $profiles */
        $profiles = static::getContainer()->get(StudentProfileRepository::class);
        $ownerProfile = $profiles->findOneByUser($owner);
        self::assertInstanceOf(StudentProfile::class, $ownerProfile);
        self::assertSame('Sahip Okulu', $ownerProfile->getSchoolName());
        self::assertSame(GradeLevel::Grade6, $ownerProfile->getGradeLevel());

        $intruderProfile = $profiles->findOneByUser($intruder);
        self::assertInstanceOf(StudentProfile::class, $intruderProfile);
        self::assertSame('Hack Okulu', $intruderProfile->getSchoolName());
    }

    public function testCsrfMissingRejected(): void
    {
        $client = static::createClient();
        $this->loginStudent($client, 'csrf@example.com');
        $client->request('GET', '/ogrenci/kurulum');

        $client->request('POST', '/ogrenci/kurulum', [
            'grade' => (string) GradeLevel::Grade2->value,
            '_token' => 'invalid',
        ]);
        self::assertResponseStatusCodeSame(403);

        /** @var UserRepository $users */
        $users = static::getContainer()->get(UserRepository::class);
        $user = $users->findOneByNormalizedEmail('csrf@example.com');
        self::assertInstanceOf(User::class, $user);
        /** @var StudentProfileRepository $profiles */
        $profiles = static::getContainer()->get(StudentProfileRepository::class);
        self::assertNull($profiles->findOneByUser($user));
    }

    public function testSafeTargetPathStillHonoured(): void
    {
        $this->createActiveUser('target@example.com', UserRole::Student);
        $client = static::createClient();
        $client->request('GET', '/hesabim');
        self::assertResponseRedirects('/giris');
        $session = $client->getRequest()->getSession();
        $session->set('_security.main.target_path', '/hesabim');
        $session->save();

        $crawler = $client->request('GET', '/giris');
        $client->submit($crawler->selectButton('Giriş yap')->form([
            '_username' => 'target@example.com',
            '_password' => 'Guclu-Parola-123!',
        ]));
        self::assertResponseRedirects('/hesabim');
    }

    private function loginStudent(KernelBrowser $client, string $email): User
    {
        $user = $this->createActiveUser($email, UserRole::Student);
        $crawler = $client->request('GET', '/giris');
        $client->submit($crawler->selectButton('Giriş yap')->form([
            '_username' => $email,
            '_password' => 'Guclu-Parola-123!',
        ]));
        $client->followRedirect();

        return $user;
    }

    private function createActiveUser(string $email, UserRole $role): User
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var UserFactory $factory */
        $factory = static::getContainer()->get(UserFactory::class);
        /** @var UserAccountLifecycle $lifecycle */
        $lifecycle = static::getContainer()->get(UserAccountLifecycle::class);
        $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', 'Ayşe', 'Yılmaz', $role);
        if (UserStatus::PendingVerification === $user->getStatus()) {
            $lifecycle->markEmailVerifiedAndActivate($user);
        }
        self::ensureKernelShutdown();

        return $user;
    }

    private function completeOnboarding(
        User $user,
        GradeLevel $grade,
        ?string $schoolName = null,
    ): void {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var UserRepository $users */
        $users = static::getContainer()->get(UserRepository::class);
        $fresh = $users->find($user->getId());
        self::assertInstanceOf(User::class, $fresh);
        /** @var StudentProfileManager $manager */
        $manager = static::getContainer()->get(StudentProfileManager::class);
        $dto = new StudentProfileRequest();
        $dto->gradeLevel = $grade;
        $dto->schoolName = $schoolName;
        $manager->completeOnboarding($fresh, $dto);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        if (null === $schoolName) {
            SchoolListFixtures::assignStudentSchool($em, $fresh);
        }
        self::ensureKernelShutdown();
    }

    private function assignFixtureSchool(User $user): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        SchoolListFixtures::assignStudentSchool($em, $user);
        self::ensureKernelShutdown();
    }

    private function onboardingToken(\Symfony\Component\DomCrawler\Crawler $crawler): string
    {
        return (string) $crawler->filter('[data-testid="student-onboarding-form"] input[name="_token"]')->attr('value');
    }

    /**
     * @return array{province: string, district: string, school: string}
     */
    private function schoolPlaces(): array
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $now = new \DateTimeImmutable('2026-12-22 12:00:00');
        $province = \App\Entity\Location::create(\App\Enum\LocationLevel::Province, 'Akis Ili', null, $now);
        $district = \App\Entity\Location::create(\App\Enum\LocationLevel::District, 'Akis Ilcesi', $province, $now);
        $school = \App\Entity\Location::create(\App\Enum\LocationLevel::School, 'Akis Okulu', $district, $now);
        $em->persist($province);
        $em->persist($district);
        $em->persist($school);
        $em->flush();
        $ids = [
            'province' => $province->getId()->toRfc4122(),
            'district' => $district->getId()->toRfc4122(),
            'school' => $school->getId()->toRfc4122(),
        ];
        self::ensureKernelShutdown();

        return $ids;
    }

    protected function tearDown(): void
    {
        try {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $sm = $em->getConnection()->createSchemaManager();
            if ($sm->tablesExist(['student_profiles'])) {
                $em->getConnection()->executeStatement('DELETE FROM student_profiles');
            }
            if ($sm->tablesExist(['school_suggestions'])) {
                $em->getConnection()->executeStatement('DELETE FROM school_suggestions WHERE suggested_by_user_id IN (SELECT id FROM users)');
            }
            if ($sm->tablesExist(['locations'])) {
                $em->getConnection()->executeStatement("DELETE FROM locations WHERE name IN ('Akis Okulu', 'Akis Ilcesi', 'Akis Ili') AND level = 'school'");
                $em->getConnection()->executeStatement("DELETE FROM locations WHERE name = 'Akis Ilcesi' AND level = 'district'");
                $em->getConnection()->executeStatement("DELETE FROM locations WHERE name = 'Akis Ili' AND level = 'province'");
            }
            if ($sm->tablesExist(['users'])) {
                $em->getConnection()->executeStatement('DELETE FROM users');
            }
        } catch (\Throwable) {
        }
        parent::tearDown();
    }
}
