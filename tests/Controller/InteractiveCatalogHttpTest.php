<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Dto\StudentProfileRequest;
use App\Entity\LearningContent;
use App\Entity\Subject;
use App\Entity\User;
use App\Enum\GradeLevel;
use App\Enum\LearningContentScope;
use App\Enum\LearningContentType;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\InteractiveAttemptRepository;
use App\Repository\UserRepository;
use App\RolePreview\DemoAccountProvisioner;
use App\RolePreview\RolePreviewRole;
use App\Service\LearningContentManager;
use App\Service\StudentProfileManager;
use App\Service\SubjectManager;
use App\Service\UserFactory;
use App\Tests\Support\DemoAccountCleanup;
use App\Tests\Support\SchoolListFixtures;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class InteractiveCatalogHttpTest extends WebTestCase
{
    private const PASSWORD = 'Guclu-Parola-123!';

    protected function tearDown(): void
    {
        if (static::$booted) {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            DemoAccountCleanup::release($em->getConnection());
        }
        $this->purge();
        parent::tearDown();
    }

    public function testCatalogFiltersGuestPlayAndStudentResultsStayPrivate(): void
    {
        $client = static::createClient();
        $this->purge();

        $author = $this->user('g81b_author@example.com', UserRole::SuperAdmin);
        $reviewer = $this->user('g81b_reviewer@example.com', UserRole::SuperAdmin);
        $student = $this->user('g81b_student@example.com', UserRole::Student);
        $other = $this->user('g81b_other@example.com', UserRole::Student);
        $this->completeOnboarding($student, GradeLevel::Grade3);
        $this->completeOnboarding($other, GradeLevel::Grade3);
        $client = static::createClient();
        $author = $this->reloadUser($author);
        $reviewer = $this->reloadUser($reviewer);
        $student = $this->reloadUser($student);
        $other = $this->reloadUser($other);

        $math = $this->subject($author, 'g81b_mat', 'Matematik G81B');
        $science = $this->subject($author, 'g81b_fen', 'Fen G81B');
        $guestGame = $this->publishGame($author, $reviewer, $math, GradeLevel::Grade3, 'g81b_guest', 'Misafir balon', true);
        $privateGame = $this->publishGame($author, $reviewer, $math, GradeLevel::Grade3, 'g81b_private', 'Ozel balon', false);
        $this->publishGame($author, $reviewer, $math, GradeLevel::Grade4, 'g81b_grade4', 'Dortuncu balon', true);
        $this->publishGame($author, $reviewer, $science, GradeLevel::Grade3, 'g81b_fen_game', 'Fen balon', true);

        $client->request('GET', '/oyunlar');
        self::assertResponseIsSuccessful();
        $guestHtml = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Misafir balon', $guestHtml);
        self::assertStringContainsString('Fen balon', $guestHtml);
        self::assertStringNotContainsString('Ozel balon', $guestHtml);

        // Filters only offer grades and subjects that have games (no 9–12 while high school is off).
        self::assertStringContainsString('<option value="3"', $guestHtml);
        self::assertStringContainsString('<option value="4"', $guestHtml);
        self::assertStringNotContainsString('<option value="12"', $guestHtml);
        self::assertStringContainsString('Fen G81B', $guestHtml);
        $client->request('GET', '/oyunlar?sinif=4');
        self::assertStringNotContainsString('Fen G81B</option>', (string) $client->getResponse()->getContent(), 'Grade 4 has no science game.');

        $client->request('GET', '/oyunlar?sinif=3&ders=g81b_mat');
        self::assertResponseIsSuccessful();
        $filtered = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Misafir balon', $filtered);
        self::assertStringNotContainsString('Fen balon', $filtered);
        self::assertStringNotContainsString('Dortuncu balon', $filtered);

        $client->request('GET', '/etkinlik/'.$guestGame->getId()->toRfc4122());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('sandbox="allow-scripts allow-top-navigation-by-user-activation"', (string) $client->getResponse()->getContent());
        self::assertStringNotContainsString('allow-same-origin', (string) $client->getResponse()->getContent());

        $client->request('GET', '/etkinlik/'.$privateGame->getId()->toRfc4122());
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/etkinlik/'.$privateGame->getId()->toRfc4122().'/oynat');
        self::assertResponseStatusCodeSame(404);

        $client->loginUser($this->reloadUser($student));
        $client->request('GET', '/ogrenci/oyunlar');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
        $studentHtml = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Misafir balon', $studentHtml);
        self::assertStringContainsString('Ozel balon', $studentHtml);
        self::assertStringContainsString('Fen balon', $studentHtml);
        self::assertStringNotContainsString('Dortuncu balon', $studentHtml);
        self::assertStringContainsString('Balon patlatma', $studentHtml);

        $client->request('GET', '/ogrenci/oyunlar?sinif=4');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Dortuncu balon', (string) $client->getResponse()->getContent());
        self::assertStringNotContainsString('Misafir balon', (string) $client->getResponse()->getContent());
        $client->request('GET', '/ogrenci/oyunlar?sinif=9');
        self::assertSelectorExists('a[href="/ogrenci/oyunlar?sinif=3"]', 'Empty grade links to grades that have games.');

        $client->request('GET', '/ogrenci/simulasyonlar');
        self::assertResponseIsSuccessful();

        $client->request('GET', '/etkinlik/'.$privateGame->getId()->toRfc4122());
        self::assertResponseIsSuccessful();
        $token = $client->getCrawler()->filter('[data-interactive-player]')->attr('data-csrf');
        self::assertNotEmpty($token);

        $client->request('POST', '/etkinlik/'.$privateGame->getId()->toRfc4122().'/sonuc', [
            '_token' => $token,
            'score' => '12',
            'correct' => '3',
            'wrong' => '1',
            'durationSec' => '40',
            'bestStreak' => '2',
        ]);
        self::assertResponseIsSuccessful();
        self::assertSame(['saved' => true], json_decode((string) $client->getResponse()->getContent(), true));

        $client->request('POST', '/etkinlik/'.$privateGame->getId()->toRfc4122().'/sonuc', [
            '_token' => $token,
            'score' => '100001',
            'correct' => '1',
            'wrong' => '0',
            'durationSec' => '1',
        ]);
        self::assertResponseStatusCodeSame(422);

        $client->request('POST', '/etkinlik/'.$privateGame->getId()->toRfc4122().'/sonuc', [
            'score' => '1',
            'correct' => '1',
            'wrong' => '0',
            'durationSec' => '1',
        ]);
        self::assertResponseStatusCodeSame(403);

        $client->request('GET', '/ogrenci/oyunlar');
        self::assertStringContainsString('Ozel balon — 12 puan', (string) $client->getResponse()->getContent());
        self::assertStringContainsString('>12<', (string) $client->getResponse()->getContent());

        $client->loginUser($this->reloadUser($other));
        $client->request('GET', '/ogrenci/oyunlar');
        self::assertResponseIsSuccessful();
        $otherHtml = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString('Ozel balon — 12 puan', $otherHtml);
        self::assertStringContainsString('Henüz kayıtlı sonuç yok.', $otherHtml);

        $attempts = static::getContainer()->get(InteractiveAttemptRepository::class);
        self::assertInstanceOf(InteractiveAttemptRepository::class, $attempts);
        self::assertSame(1, $attempts->countForUser($this->reloadUser($student)));
        self::assertSame(0, $attempts->countForUser($this->reloadUser($other)));
        self::assertSame(12, $attempts->bestScoreForUser($this->reloadUser($student)));
    }

    public function testTeacherPanelListsTheCatalogButParentsDoNot(): void
    {
        $client = static::createClient();
        $this->purge();
        $author = $this->user('g81b_pauthor@example.com', UserRole::SuperAdmin);
        $reviewer = $this->user('g81b_previewer@example.com', UserRole::SuperAdmin);
        $math = $this->subject($author, 'g81b_pmat', 'Matematik G81B');
        $this->publishGame($author, $reviewer, $math, GradeLevel::Grade5, 'g81b_p5', 'Panel balon', false);
        $this->publishGame($author, $reviewer, $math, GradeLevel::Grade6, 'g81b_p6', 'Altinci balon', true);

        $factory = static::getContainer()->get(UserFactory::class);
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserFactory::class, $factory);
        self::assertInstanceOf(UserRepository::class, $users);
        $provisioner = static::getContainer()->get(DemoAccountProvisioner::class);
        self::assertInstanceOf(DemoAccountProvisioner::class, $provisioner);
        $teacher = $provisioner->ensure(RolePreviewRole::Teacher, '127.0.0.1');
        $parent = $factory->createAndPersist('g81b_panel_parent@example.com', self::PASSWORD, 'Ada', 'Yilmaz', UserRole::Parent);
        $parent->markEmailVerified(new \DateTimeImmutable('now'));
        $parent->transitionTo(UserStatus::Active);
        $users->save($parent);
        foreach ([[$teacher, '/ogretmen']] as [$account, $prefix]) {
            $client->loginUser($account);

            $client->request('GET', $prefix.'/oyunlar');
            self::assertResponseIsSuccessful($prefix);
            self::assertSelectorExists('[data-testid="panel-interactive-catalog"]');
            self::assertStringContainsString('Panel balon', (string) $client->getResponse()->getContent(), 'Default grade 5 shows non-guest games too.');
            self::assertSelectorExists('a[href="'.$prefix.'/oyunlar"]', 'Menu item in the panel.');
            self::assertSelectorExists('a[href="'.$prefix.'/simulasyonlar"]');

            $client->request('GET', $prefix.'/oyunlar?sinif=6');
            self::assertStringContainsString('Altinci balon', (string) $client->getResponse()->getContent());
            $client->request('GET', $prefix.'/oyunlar?sinif=1');
            self::assertSelectorExists('a[href="'.$prefix.'/oyunlar?sinif=5"]', 'Empty grade links to grades that have games.');
            $client->request('GET', $prefix.'/simulasyonlar');
            self::assertResponseIsSuccessful();
        }

        // Parents follow their child; they get no catalog page or menu item.
        $client->loginUser($parent);
        $client->request('GET', '/veli/oyunlar');
        self::assertResponseStatusCodeSame(404);
    }

    public function testResultPostIsRateLimitedPerSession(): void
    {
        $client = static::createClient();
        $this->purge();
        $author = $this->user('g81b_author@example.com', UserRole::SuperAdmin);
        $reviewer = $this->user('g81b_reviewer@example.com', UserRole::SuperAdmin);
        $student = $this->user('g81b_student@example.com', UserRole::Student);
        $this->completeOnboarding($student, GradeLevel::Grade3);
        $client = static::createClient();
        $author = $this->reloadUser($author);
        $reviewer = $this->reloadUser($reviewer);
        $student = $this->reloadUser($student);
        $math = $this->subject($author, 'g81b_mat', 'Matematik G81B');
        $game = $this->publishGame($author, $reviewer, $math, GradeLevel::Grade3, 'g81b_guest', 'Misafir balon', true);

        $client->loginUser($student);
        $client->request('GET', '/etkinlik/'.$game->getId()->toRfc4122());
        self::assertResponseIsSuccessful();
        $token = (string) $client->getCrawler()->filter('[data-interactive-player]')->attr('data-csrf');

        for ($i = 0; $i < 20; ++$i) {
            $this->postResult($client, $game, $token, 5);
            self::assertResponseIsSuccessful();
        }
        $this->postResult($client, $game, $token, 5);
        self::assertResponseStatusCodeSame(429);
    }

    public function testGuestCannotSaveAResult(): void
    {
        $client = static::createClient();
        $this->purge();
        $author = $this->user('g81b_author@example.com', UserRole::SuperAdmin);
        $reviewer = $this->user('g81b_reviewer@example.com', UserRole::SuperAdmin);
        $math = $this->subject($author, 'g81b_mat', 'Matematik G81B');
        $game = $this->publishGame($author, $reviewer, $math, GradeLevel::Grade3, 'g81b_guest', 'Misafir balon', true);

        $client->request('POST', '/etkinlik/'.$game->getId()->toRfc4122().'/sonuc', [
            'score' => '4',
            'correct' => '1',
            'wrong' => '0',
            'durationSec' => '8',
        ]);
        self::assertResponseRedirects();
    }

    private function postResult(KernelBrowser $client, LearningContent $game, string $token, int $score): void
    {
        $client->request('POST', '/etkinlik/'.$game->getId()->toRfc4122().'/sonuc', [
            '_token' => $token,
            'score' => (string) $score,
            'correct' => '1',
            'wrong' => '0',
            'durationSec' => '5',
        ]);
    }

    private function publishGame(
        User $author,
        User $reviewer,
        Subject $subject,
        GradeLevel $grade,
        string $code,
        string $title,
        bool $guest,
    ): LearningContent {
        $manager = static::getContainer()->get(LearningContentManager::class);
        self::assertInstanceOf(LearningContentManager::class, $manager);
        $draft = $manager->createDraft(
            $author,
            LearningContentScope::Platform,
            null,
            $subject,
            $grade,
            LearningContentType::EducationalGame,
            $code,
            $title,
            null,
            ['engine' => 'game:balon', 'data' => ['title' => $title, 'guest' => $guest, 'signupUrl' => '/kayit']],
            [],
            'g81b_create',
        );
        $manager->submitForReview($draft, $author, 'g81b_submit');
        $published = $this->reload($draft);
        $manager->publish($published, $reviewer, 'g81b_publish');

        return $this->reload($draft);
    }

    private function user(string $email, UserRole $role): User
    {
        $factory = static::getContainer()->get(UserFactory::class);
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserFactory::class, $factory);
        self::assertInstanceOf(UserRepository::class, $users);
        $created = $factory->createAndPersist($email, self::PASSWORD, 'Ada', 'Yilmaz', UserRole::Student);
        if (UserRole::SuperAdmin === $role) {
            $created->addGlobalRole(UserRole::SuperAdmin);
        }
        $created->markEmailVerified(new \DateTimeImmutable('now'));
        $created->transitionTo(UserStatus::Active);
        $users->save($created);

        return $created;
    }

    private function completeOnboarding(User $user, GradeLevel $grade): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        $fresh = $users->find($user->getId());
        self::assertInstanceOf(User::class, $fresh);
        $manager = static::getContainer()->get(StudentProfileManager::class);
        self::assertInstanceOf(StudentProfileManager::class, $manager);
        $dto = new StudentProfileRequest();
        $dto->gradeLevel = $grade;
        $manager->completeOnboarding($fresh, $dto);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        SchoolListFixtures::assignStudentSchool($em, $fresh);
        self::ensureKernelShutdown();
    }

    private function reloadUser(User $user): User
    {
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        $fresh = $users->find($user->getId());
        self::assertInstanceOf(User::class, $fresh);

        return $fresh;
    }

    private function subject(User $actor, string $code, string $name): Subject
    {
        $subjects = static::getContainer()->get(SubjectManager::class);
        self::assertInstanceOf(SubjectManager::class, $subjects);

        return $subjects->create($actor, $code, $name, 'g81b_subject');
    }

    private function reload(LearningContent $content): LearningContent
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $fresh = $em->find(LearningContent::class, $content->getId());
        self::assertInstanceOf(LearningContent::class, $fresh);

        return $fresh;
    }

    private function purge(): void
    {
        if (!static::$booted) {
            return;
        }
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $connection = $em->getConnection();
        $connection->executeStatement("DELETE ia FROM interactive_attempts ia INNER JOIN users u ON u.id = ia.user_id WHERE u.normalized_email LIKE 'g81b_%@example.com'");
        $connection->executeStatement("DELETE FROM learning_contents WHERE code LIKE 'g81b%'");
        $connection->executeStatement("DELETE FROM subjects WHERE code LIKE 'g81b%'");
        $connection->executeStatement("DELETE sp FROM student_profiles sp INNER JOIN users u ON u.id = sp.user_id WHERE u.normalized_email LIKE 'g81b_%@example.com'");
        $connection->executeStatement("DELETE FROM legal_consents WHERE user_id IN (SELECT id FROM users WHERE normalized_email LIKE 'g81b_%@example.com')");
        $connection->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'g81b_%@example.com'");
        $em->clear();
    }
}
