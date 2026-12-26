<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Dto\StudentProfileRequest;
use App\Entity\Assessment;
use App\Entity\CurriculumLearningOutcome;
use App\Entity\Question;
use App\Entity\Subject;
use App\Entity\User;
use App\Enum\AssessmentScope;
use App\Enum\AssessmentType;
use App\Enum\GradeLevel;
use App\Enum\NavigationMode;
use App\Enum\OptionOrderMode;
use App\Enum\QuestionDifficulty;
use App\Enum\QuestionOrderMode;
use App\Enum\QuestionScope;
use App\Enum\QuestionType;
use App\Enum\ResourceAccessClass;
use App\Enum\ResultReleasePolicy;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Question\Content\QuestionContentDocument;
use App\Repository\QuestionRevisionRepository;
use App\Repository\UserRepository;
use App\Service\AccessPackageManager;
use App\Service\AssessmentManager;
use App\Service\CurriculumLearningOutcomeManager;
use App\Service\CurriculumProgramManager;
use App\Service\CurriculumTopicManager;
use App\Service\CurriculumUnitManager;
use App\Service\QuestionManager;
use App\Service\StudentProfileManager;
use App\Service\SubjectManager;
use App\Service\UserAccountLifecycle;
use App\Service\UserFactory;
use App\Tests\Support\QuestionBankDbCleanup;
use App\Tests\Support\SchoolListFixtures;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class StudentSavedQuestionsHttpTest extends WebTestCase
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

    public function testStudentSavesNotesAndRemovesAQuestion(): void
    {
        $code = $this->seed('sq1');
        $student = $this->createActive('saved-student@example.com', UserRole::Student);
        $this->completeOnboarding($student, GradeLevel::Grade5);
        $client = static::createClient();
        $this->login($client, 'saved-student@example.com');
        $this->finish($client, $code);

        $crawler = $client->request('GET', '/ogrenci/testler/'.$code.'/sonuc');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="saved-question-save"]');
        $saveForm = $crawler->filter('[data-testid="saved-question-save"]')->first()->closest('form');
        self::assertNotNull($saveForm);
        $token = (string) $saveForm->filter('input[name="_token"]')->attr('value');
        $key = $code.':1';

        $client->request('POST', '/ogrenci/kaydettiklerim/kaydet', ['_token' => 'bad', 'key' => $key]);
        self::assertResponseStatusCodeSame(403);

        $client->request('POST', '/ogrenci/kaydettiklerim/kaydet', ['_token' => $token, 'key' => $key]);
        $client->followRedirect();
        self::assertSelectorExists('[data-testid="saved-question-remove"]');

        $client->request('GET', '/ogrenci/kaydettiklerim');
        self::assertResponseIsSuccessful();
        $cache = (string) $client->getResponse()->headers->get('Cache-Control');
        self::assertStringContainsString('no-store', $cache);
        self::assertStringContainsString('private', $cache);
        $html = (string) $client->getResponse()->getContent();
        self::assertSelectorExists('[data-testid="saved-list"]');
        self::assertStringContainsString('Kayit sorusu bir', $html);
        self::assertStringContainsString('Doğru cevap', $html);
        self::assertStringNotContainsString('style=', $html);
        self::assertStringNotContainsString('opt_b', $html);

        $noteToken = (string) $client->getCrawler()->filter('[data-testid="saved-note"] input[name="_token"]')->attr('value');
        $client->request('POST', '/ogrenci/kaydettiklerim/not', ['_token' => $noteToken, 'key' => $key, 'note' => 'Bunu tekrar bak']);
        $client->followRedirect();
        self::assertStringContainsString('Bunu tekrar bak', (string) $client->getResponse()->getContent());

        $client->request('POST', '/ogrenci/kaydettiklerim/not', ['_token' => $noteToken, 'key' => $key, 'note' => 'Kotü <not>']);
        $client->followRedirect();
        self::assertStringContainsString('300 karakter', (string) $client->getResponse()->getContent());
        self::assertStringContainsString('Bunu tekrar bak', (string) $client->getResponse()->getContent());

        $client->request('POST', '/ogrenci/kaydettiklerim/not', ['_token' => $noteToken, 'key' => $key, 'note' => 'Ikinci not']);
        $client->followRedirect();
        self::assertStringContainsString('Ikinci not', (string) $client->getResponse()->getContent());
        self::assertStringNotContainsString('Bunu tekrar bak', (string) $client->getResponse()->getContent());

        $removeForm = $client->getCrawler()->filter('[data-testid="saved-question-remove"]')->closest('form');
        self::assertNotNull($removeForm);
        $removeToken = (string) $removeForm->filter('input[name="_token"]')->attr('value');
        $client->request('POST', '/ogrenci/kaydettiklerim/kaldir', ['_token' => $removeToken, 'key' => $key, 'donus' => 'list']);
        $client->followRedirect();
        self::assertSelectorExists('[data-testid="saved-empty"]');
        self::assertStringNotContainsString('Kayit sorusu bir', (string) $client->getResponse()->getContent());
    }

    public function testForeignCodeMissingPositionAnonymousAndTeacher(): void
    {
        $code = $this->seed('sq2');
        $owner = $this->createActive('saved-owner@example.com', UserRole::Student);
        $this->completeOnboarding($owner, GradeLevel::Grade5);
        $other = $this->createActive('saved-other@example.com', UserRole::Student);
        $this->completeOnboarding($other, GradeLevel::Grade5);
        $this->createActive('saved-teacher@example.com', UserRole::Teacher);

        $ownerClient = static::createClient();
        $this->login($ownerClient, 'saved-owner@example.com');
        $this->finish($ownerClient, $code);
        $crawler = $ownerClient->request('GET', '/ogrenci/testler/'.$code.'/sonuc');
        $token = (string) $crawler->filter('input[name="_token"]')->first()->attr('value');
        $ownerClient->request('POST', '/ogrenci/kaydettiklerim/kaydet', ['_token' => $token, 'key' => $code.':99']);
        self::assertResponseStatusCodeSame(404);

        self::ensureKernelShutdown();
        $otherClient = static::createClient();
        $this->login($otherClient, 'saved-other@example.com');
        $otherCrawler = $otherClient->request('GET', '/ogrenci/kaydettiklerim');
        self::assertResponseIsSuccessful();
        $saveToken = (string) $otherCrawler->filter('[data-testid="saved-csrf"]')->attr('value');
        $otherClient->request('POST', '/ogrenci/kaydettiklerim/kaydet', ['_token' => $saveToken, 'key' => $code.':1']);
        self::assertResponseStatusCodeSame(404);

        self::ensureKernelShutdown();
        $anon = static::createClient();
        $anon->request('GET', '/ogrenci/kaydettiklerim');
        self::assertResponseRedirects('/giris');

        self::ensureKernelShutdown();
        $teacher = static::createClient();
        $this->login($teacher, 'saved-teacher@example.com');
        $teacher->request('GET', '/ogrenci/kaydettiklerim');
        self::assertResponseStatusCodeSame(403);
    }

    public function testThreeHundredFirstSaveIsRejected(): void
    {
        $code = $this->seed('sq3');
        $student = $this->createActive('saved-limit@example.com', UserRole::Student);
        $this->completeOnboarding($student, GradeLevel::Grade5);
        $client = static::createClient();
        $this->login($client, 'saved-limit@example.com');
        $this->finish($client, $code);

        self::ensureKernelShutdown();
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $connection = $em->getConnection();
        for ($i = 1; $i <= 300; ++$i) {
            $connection->executeStatement(
                'INSERT INTO student_saved_questions (user_id, item_key, note, saved_at) SELECT id, ?, NULL, UTC_TIMESTAMP() FROM users WHERE email = ?',
                [\sprintf('aaaaaaaaaaaaaaaaaaaaaaaaaaaa%04d:1', $i), 'saved-limit@example.com'],
            );
        }
        self::ensureKernelShutdown();

        $client = static::createClient();
        $this->login($client, 'saved-limit@example.com');
        $crawler = $client->request('GET', '/ogrenci/testler/'.$code.'/sonuc');
        $saveForm = $crawler->filter('[data-testid="saved-question-save"]')->first()->closest('form');
        self::assertNotNull($saveForm);
        $token = (string) $saveForm->filter('input[name="_token"]')->attr('value');
        $client->request('POST', '/ogrenci/kaydettiklerim/kaydet', ['_token' => $token, 'key' => $code.':1']);
        $client->followRedirect();
        self::assertStringContainsString('En fazla 300 soru', (string) $client->getResponse()->getContent());

        self::ensureKernelShutdown();
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        self::assertSame(300, (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM student_saved_questions'));
        self::ensureKernelShutdown();
    }

    private function finish(KernelBrowser $client, string $code): void
    {
        $crawler = $client->request('GET', '/ogrenci/testler/'.$code);
        $client->submit($crawler->filter('#student-test-start')->form());
        $client->followRedirect();
        foreach ([1, 2] as $position) {
            $crawler = $client->request('GET', '/ogrenci/testler/'.$code.'/coz?s='.$position);
            $client->request('POST', '/ogrenci/testler/'.$code.'/cevap', [
                '_token' => (string) $crawler->filter('#student-test-answer input[name="_token"]')->attr('value'),
                'position' => (string) $position,
                'choice' => '2',
                'expected_version' => (string) $crawler->filter('input[name="expected_version"]')->attr('value'),
            ]);
            $client->followRedirect();
        }
        $crawler = $client->request('GET', '/ogrenci/testler/'.$code.'/coz?s=1');
        $client->request('POST', '/ogrenci/testler/'.$code.'/bitir', [
            '_token' => (string) $crawler->filter('#student-test-finish input[name="_token"]')->attr('value'),
            'confirm' => '1',
        ]);
        $client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    private function seed(string $prefix): string
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $container = static::getContainer();
        $factory = $container->get(UserFactory::class);
        $users = $container->get(UserRepository::class);
        self::assertInstanceOf(UserFactory::class, $factory);
        self::assertInstanceOf(UserRepository::class, $users);
        $author = $factory->createAndPersist($prefix.'-sa@example.com', 'Guclu-Parola-123!', 'S', 'A', UserRole::Student);
        $author->markEmailVerified(new \DateTimeImmutable('2026-01-01 00:00:00'));
        $author->transitionTo(UserStatus::Active);
        $author->addGlobalRole(UserRole::SuperAdmin);
        $users->save($author);
        $publisher = $factory->createAndPersist($prefix.'-ed@example.com', 'Guclu-Parola-123!', 'E', 'D', UserRole::Teacher);
        $publisher->markEmailVerified(new \DateTimeImmutable('2026-01-01 00:00:00'));
        $publisher->transitionTo(UserStatus::Active);
        $publisher->addGlobalRole(UserRole::Admin);
        $users->save($publisher);

        $subjects = $container->get(SubjectManager::class);
        $programs = $container->get(CurriculumProgramManager::class);
        $units = $container->get(CurriculumUnitManager::class);
        $topics = $container->get(CurriculumTopicManager::class);
        $outcomes = $container->get(CurriculumLearningOutcomeManager::class);
        $questions = $container->get(QuestionManager::class);
        $assessments = $container->get(AssessmentManager::class);
        self::assertInstanceOf(SubjectManager::class, $subjects);
        self::assertInstanceOf(CurriculumProgramManager::class, $programs);
        self::assertInstanceOf(CurriculumUnitManager::class, $units);
        self::assertInstanceOf(CurriculumTopicManager::class, $topics);
        self::assertInstanceOf(CurriculumLearningOutcomeManager::class, $outcomes);
        self::assertInstanceOf(QuestionManager::class, $questions);
        self::assertInstanceOf(AssessmentManager::class, $assessments);

        $subject = $subjects->create($author, $prefix.'_s', 'Matematik', 'create_s');
        $program = $programs->createDraft($subject, $author, GradeLevel::Grade5, $prefix.'_p', 'P', '1.0', 'create_p');
        $unit = $units->create($program, $author, $prefix.'_u', 'U', 1, 'create_u');
        $topic = $topics->createRoot($unit, $author, $prefix.'_t', 'T', 1, 'create_t');
        $outcome = $outcomes->create($topic, $author, $prefix.'_lo', 'Kazanim', 1, 'create_lo');
        $programs->publish($program, $author, 'publish_p');
        $first = $this->question($questions, $author, $publisher, $subject, $outcome, 'Kayit sorusu bir');
        $second = $this->question($questions, $author, $publisher, $subject, $outcome, 'Kayit sorusu iki');
        $assessment = $this->publishAssessment($assessments, $author, $publisher, $subject, $first, $second);
        $code = $assessment->getCode();
        self::ensureKernelShutdown();

        return $code;
    }

    private function question(QuestionManager $questions, User $author, User $publisher, Subject $subject, CurriculumLearningOutcome $outcome, string $stem): Question
    {
        $question = $questions->createDraftQuestion(
            $author,
            QuestionScope::Platform,
            null,
            $subject,
            GradeLevel::Grade5,
            QuestionType::SingleChoice,
            QuestionContentDocument::paragraph($stem),
            QuestionContentDocument::paragraph('Cozum '.$stem)->toArray(),
            [
                ['stableKey' => 'opt_a', 'content' => QuestionContentDocument::paragraph($stem.' A'), 'position' => 1],
                ['stableKey' => 'opt_b', 'content' => QuestionContentDocument::paragraph($stem.' B'), 'position' => 2],
            ],
            ['correctStableKey' => 'opt_b'],
            [['learningOutcome' => $outcome, 'isPrimary' => true]],
            QuestionDifficulty::Easy,
            'create_q_'.substr(sha1($stem), 0, 12),
        );
        $questions->submitForReview($question, $author, 'ready_for_review');
        $questions->publish($question, $publisher, 'publish_approved');

        return $question;
    }

    private function publishAssessment(AssessmentManager $assessments, User $author, User $publisher, Subject $subject, Question $first, Question $second): Assessment
    {
        $revisions = static::getContainer()->get(QuestionRevisionRepository::class);
        self::assertInstanceOf(QuestionRevisionRepository::class, $revisions);
        $items = [];
        $position = 1;
        foreach ([$first, $second] as $question) {
            $revision = $revisions->findForQuestionNumber($question, $question->getCurrentRevisionNumber());
            self::assertNotNull($revision);
            $items[] = [
                'questionId' => $question->getId(),
                'questionRevisionId' => $revision->getId(),
                'position' => $position,
                'points' => '1.00',
                'penaltyPoints' => '0.00',
                'required' => true,
            ];
            ++$position;
        }
        $assessment = $assessments->createDraftAssessment(
            $author,
            AssessmentScope::Platform,
            null,
            AssessmentType::Quiz,
            GradeLevel::Grade5,
            'Kayit testi',
            null,
            null,
            null,
            NavigationMode::Free,
            QuestionOrderMode::Fixed,
            OptionOrderMode::Fixed,
            ResultReleasePolicy::Manual,
            null,
            [[
                'title' => 'Bolum',
                'instructions' => null,
                'position' => 1,
                'durationSeconds' => null,
                'questionOrderMode' => QuestionOrderMode::Fixed,
                'items' => $items,
            ]],
            'create_'.substr(sha1($first->getId()->toRfc4122()), 0, 16),
            $subject,
        );
        $assessments->submitForReview($assessment, $author, 'ready_for_review');
        $assessments->publish($assessment, $publisher, 'publish_approved');
        $packages = static::getContainer()->get(AccessPackageManager::class);
        self::assertInstanceOf(AccessPackageManager::class, $packages);
        $packages->setAssessmentAccessPolicy($assessment, $publisher, ResourceAccessClass::Free, 'test_seed_free');

        return $assessment;
    }

    private function login(KernelBrowser $client, string $email): void
    {
        $crawler = $client->request('GET', '/giris');
        $client->submit($crawler->selectButton('Giriş yap')->form([
            '_username' => $email,
            '_password' => 'Guclu-Parola-123!',
        ]));
        $client->followRedirect();
    }

    private function createActive(string $email, UserRole $role): User
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $factory = static::getContainer()->get(UserFactory::class);
        $lifecycle = static::getContainer()->get(UserAccountLifecycle::class);
        self::assertInstanceOf(UserFactory::class, $factory);
        self::assertInstanceOf(UserAccountLifecycle::class, $lifecycle);
        $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', 'Ayşe', 'Yılmaz', $role);
        if (UserStatus::PendingVerification === $user->getStatus()) {
            $lifecycle->markEmailVerifiedAndActivate($user);
        }
        self::ensureKernelShutdown();

        return $user;
    }

    private function completeOnboarding(User $user, GradeLevel $grade): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $users = static::getContainer()->get(UserRepository::class);
        $manager = static::getContainer()->get(StudentProfileManager::class);
        self::assertInstanceOf(UserRepository::class, $users);
        self::assertInstanceOf(StudentProfileManager::class, $manager);
        $fresh = $users->find($user->getId());
        self::assertInstanceOf(User::class, $fresh);
        $dto = new StudentProfileRequest();
        $dto->gradeLevel = $grade;
        $manager->completeOnboarding($fresh, $dto);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        SchoolListFixtures::assignStudentSchool($em, $fresh);
        self::ensureKernelShutdown();
    }

    private function purge(): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $connection = $em->getConnection();
        if ($connection->createSchemaManager()->tablesExist(['student_saved_questions'])) {
            $connection->executeStatement('DELETE FROM student_saved_questions');
        }
        QuestionBankDbCleanup::deleteTables($connection, [
            'student_profiles',
            'security_audit_events',
        ]);
        foreach (['curriculum_learning_outcomes', 'curriculum_topics', 'curriculum_units', 'curriculum_programs'] as $table) {
            if ($connection->createSchemaManager()->tablesExist([$table])) {
                $connection->executeStatement('DELETE FROM '.$table.' WHERE code LIKE \'sq%\'');
            }
        }
        if ($connection->createSchemaManager()->tablesExist(['subjects'])) {
            $connection->executeStatement('DELETE FROM subjects WHERE code LIKE \'sq%\'');
        }
        if ($connection->createSchemaManager()->tablesExist(['users'])) {
            foreach (['outcome_mastery_snapshots', 'user_notification_mutes', 'student_badges', 'student_mistake_mastery', 'student_topic_progress', 'student_profiles'] as $table) {
                if ($connection->createSchemaManager()->tablesExist([$table])) {
                    $connection->executeStatement(
                        'DELETE FROM '.$table.' WHERE user_id IN (SELECT id FROM users WHERE email LIKE \'saved-%\' OR email LIKE \'sq%\')',
                    );
                }
            }
            if ($connection->createSchemaManager()->tablesExist(['user_notifications'])) {
                $connection->executeStatement(
                    'DELETE FROM user_notifications WHERE recipient_id IN (SELECT id FROM users WHERE email LIKE \'saved-%\' OR email LIKE \'sq%\')',
                );
            }
            $connection->executeStatement('DELETE FROM users WHERE email LIKE \'saved-%\' OR email LIKE \'sq%\'');
        }
        if ($connection->createSchemaManager()->tablesExist(['institutions'])) {
            $connection->executeStatement("DELETE FROM institutions WHERE slug = 'bireysel-deneme'");
        }
        self::ensureKernelShutdown();
    }
}
