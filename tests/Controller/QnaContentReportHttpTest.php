<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Dto\StudentProfileRequest;
use App\Entity\CurriculumLearningOutcome;
use App\Entity\Subject;
use App\Entity\User;
use App\Enum\GradeLevel;
use App\Enum\LearningContentScope;
use App\Enum\LearningContentType;
use App\Enum\ResourceAccessClass;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\LearningContent\Content\LearningContentDocument;
use App\Repository\UserRepository;
use App\Service\AccessPackageManager;
use App\Service\CatalogTopicLessonManager;
use App\Service\CatalogWriteService;
use App\Service\CurriculumLearningOutcomeManager;
use App\Service\CurriculumProgramManager;
use App\Service\CurriculumTopicManager;
use App\Service\CurriculumUnitManager;
use App\Service\LearningContentManager;
use App\Service\Qna\QnaAnswerManager;
use App\Service\Qna\QnaExpertAssignmentManager;
use App\Service\Qna\QnaPublicPublicationManager;
use App\Service\Qna\QnaQuestionManager;
use App\Service\StudentProfileManager;
use App\Service\SubjectManager;
use App\Service\UserFactory;
use App\Tests\Support\AccessEntitlementDbCleanup;
use App\Tests\Support\LearningContentDbCleanup;
use App\Tests\Support\QnaDbCleanup;
use App\Tests\Support\QuestionBankDbCleanup;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

final class QnaContentReportHttpTest extends WebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanupDatabase();
    }

    public function testReportQueueDailySearchAndAuthorization(): void
    {
        $seed = $this->seedWorld();

        $anon = static::createClient();
        $anon->request('GET', '/soru-cevap?q='.rawurlencode($seed['publicTitle']));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $anon->getCrawler()->filter('[data-testid="public-qna-card"]'));
        self::assertSelectorExists('#qna-q');
        $anon->request('GET', '/soru-cevap/'.$seed['publicSlug']);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[href="/giris"]');
        self::assertSelectorNotExists('[data-testid="qna-report-form"]');
        self::assertStringNotContainsString($seed['questionId'], (string) $anon->getResponse()->getContent());
        $anon->request('POST', '/soru-cevap/'.$seed['publicSlug'].'/bildir', ['reason' => 'spam']);
        self::assertResponseRedirects('/giris');

        $anon->request('GET', '/yonetim/bolum/soru-cevap/moderasyon/bildirimler');
        self::assertResponseRedirects('/giris');

        $student = $this->newClient();
        $this->login($student, $seed['studentEmail']);
        $show = $student->request('GET', '/ogrenci/soru-cevap/'.$seed['questionId']);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="qna-report-form"]');
        $token = (string) $show->filter('[data-testid="qna-report-form"] input[name="_token"]')->attr('value');

        $student->request('POST', '/ogrenci/soru-cevap/'.$seed['questionId'].'/bildir', [
            '_token' => 'bad',
            'reason' => 'inappropriate',
        ]);
        self::assertResponseStatusCodeSame(403);

        $student->request('POST', '/ogrenci/soru-cevap/'.$seed['questionId'].'/bildir', [
            '_token' => $token,
            'reason' => 'inappropriate',
            'note' => 'Yanitta kisisel ifade var',
        ]);
        self::assertResponseRedirects('/ogrenci/soru-cevap/'.$seed['questionId'], 303);
        $student->followRedirect();
        self::assertSelectorExists('[data-testid="qna-report-done"]');

        $other = $this->newClient();
        $this->login($other, $seed['otherStudentEmail']);
        $other->request('POST', '/ogrenci/soru-cevap/'.$seed['questionId'].'/bildir', [
            '_token' => 'x',
            'reason' => 'spam',
        ]);
        self::assertResponseStatusCodeSame(404);

        $expert = $this->newClient();
        $this->login($expert, $seed['expertEmail']);
        $expertShow = $expert->request('GET', '/calisma-alani/soru-cevap/'.$seed['questionId']);
        self::assertResponseIsSuccessful();
        $expertToken = (string) $expertShow->filter('[data-testid="qna-report-form"] input[name="_token"]')->attr('value');
        $expert->request('POST', '/calisma-alani/soru-cevap/'.$seed['questionId'].'/bildir', [
            '_token' => $expertToken,
            'reason' => 'spam',
            'note' => 'Soru dersle ilgili degil',
        ]);
        self::assertResponseRedirects('/calisma-alani/soru-cevap/'.$seed['questionId'], 303);

        $publicStudent = $this->newClient();
        $this->login($publicStudent, $seed['studentEmail']);
        $publicShow = $publicStudent->request('GET', '/soru-cevap/'.$seed['publicSlug']);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="qna-report-form"]');
        self::assertStringNotContainsString($seed['questionId'], (string) $publicStudent->getResponse()->getContent());
        $publicToken = (string) $publicShow->filter('[data-testid="qna-report-form"] input[name="_token"]')->attr('value');
        $publicStudent->request('POST', '/soru-cevap/'.$seed['publicSlug'].'/bildir', [
            '_token' => $publicToken,
            'reason' => 'personal_data',
        ]);
        self::assertResponseRedirects('/soru-cevap/'.$seed['publicSlug'], 303);

        foreach ([$seed['adminEmail'], $seed['expertEmail'], $seed['studentEmail'], $seed['teacherEmail']] as $email) {
            $denied = $this->newClient();
            $this->login($denied, $email);
            $denied->request('GET', '/yonetim/bolum/soru-cevap/moderasyon/bildirimler');
            self::assertResponseStatusCodeSame(403);
        }

        $sa = $this->newClient();
        $this->login($sa, $seed['saEmail']);
        $queue = $sa->request('GET', '/yonetim/bolum/soru-cevap/moderasyon/bildirimler');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="admin-qna-reports-list"]');
        self::assertSelectorTextContains('body', 'Açık bildirim: 3');
        self::assertStringNotContainsString($seed['studentEmail'], (string) $sa->getResponse()->getContent());
        $closeForm = $queue->filter('[data-testid="admin-qna-reports-list"] form')->first();
        $closeAction = (string) $closeForm->attr('action');
        $closeToken = (string) $closeForm->filter('input[name="_token"]')->attr('value');
        $sa->request('POST', $closeAction, [
            '_token' => $closeToken,
            'outcome' => 'dismissed',
        ]);
        self::assertResponseRedirects('/yonetim/bolum/soru-cevap/moderasyon/bildirimler', 303);
        $sa->followRedirect();
        self::assertSelectorTextContains('body', 'Açık bildirim: 2');

        $moderation = $sa->request('GET', '/yonetim/bolum/soru-cevap/moderasyon');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[href="/yonetim/bolum/soru-cevap/moderasyon/bildirimler"]');
        unset($moderation);
    }

    /**
     * @return array{
     *     saEmail: string,
     *     adminEmail: string,
     *     teacherEmail: string,
     *     expertEmail: string,
     *     studentEmail: string,
     *     otherStudentEmail: string,
     *     questionId: string,
     *     publicSlug: string,
     *     publicTitle: string
     * }
     */
    private function seedWorld(): array
    {
        self::ensureKernelShutdown();
        self::bootKernel();

        $sa = $this->persistUser('qna-rpt-sa@example.com', UserRole::SuperAdmin, 'Ust', 'Yonetici');
        $admin = $this->persistUser('qna-rpt-admin@example.com', UserRole::Admin, 'Panel', 'Yonetici');
        $teacher = $this->persistUser('qna-rpt-teacher@example.com', UserRole::Teacher, 'Normal', 'Ogretmen');
        $expert = $this->persistUser('qna-rpt-expert@example.com', UserRole::ExpertTeacher, 'Uzman', 'Ogretmen');
        $student = $this->persistUser('qna-rpt-student@example.com', UserRole::Student, 'OgrenciAd', 'Soyad');
        $other = $this->persistUser('qna-rpt-other@example.com', UserRole::Student, 'DigerAd', 'Soyad');

        $profiles = static::getContainer()->get(StudentProfileManager::class);
        self::assertInstanceOf(StudentProfileManager::class, $profiles);
        foreach ([$student, $other] as $st) {
            $dto = new StudentProfileRequest();
            $dto->gradeLevel = GradeLevel::Grade1;
            $profiles->completeOnboarding($st, $dto);
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            \App\Tests\Support\SchoolListFixtures::assignStudentSchool($em, $st);
        }

        $subjects = static::getContainer()->get(SubjectManager::class);
        self::assertInstanceOf(SubjectManager::class, $subjects);
        $subject = $subjects->create($sa, 'qna_rpt_math', 'Matematik', 'seed');
        $outcome = $this->seedOutcome($sa, $subject, 'qna_rpt');

        $catalog = static::getContainer()->get(CatalogWriteService::class);
        self::assertInstanceOf(CatalogWriteService::class, $catalog);
        $cSubject = $catalog->createSubject(GradeLevel::Grade1, 'Matematik', null, 1, 'matematik-qna-rpt');
        $catalog->assignCanonicalSubject($sa, $cSubject->getId(), $subject->getId(), 'seed');
        $catalog->publishSubject($cSubject->getId());
        $cUnit = $catalog->createUnit($cSubject->getId(), 'Sayılar', null, 0, 'sayilar-qna-rpt');
        $catalog->publishUnit($cUnit->getId());
        $cTopic = $catalog->createTopic($cUnit->getId(), 'Toplama', null, 0, 15, 'toplama-qna-rpt');
        $catalog->publishTopic($cTopic->getId());

        $contents = static::getContainer()->get(LearningContentManager::class);
        $access = static::getContainer()->get(AccessPackageManager::class);
        $placements = static::getContainer()->get(CatalogTopicLessonManager::class);
        self::assertInstanceOf(LearningContentManager::class, $contents);
        self::assertInstanceOf(AccessPackageManager::class, $access);
        self::assertInstanceOf(CatalogTopicLessonManager::class, $placements);
        $content = $contents->createDraft(
            $teacher,
            LearningContentScope::Platform,
            null,
            $subject,
            GradeLevel::Grade1,
            LearningContentType::TopicExplanation,
            'qna_rpt_lc',
            'Toplama Anlatimi',
            null,
            LearningContentDocument::paragraph('Toplama dersi'),
            [['learningOutcome' => $outcome, 'isPrimary' => true]],
            'seed',
        );
        $contents->submitForReview($content, $teacher, 'seed');
        $contents->publish($content, $admin, 'seed');
        $access->setLearningContentAccessPolicy($content, $admin, ResourceAccessClass::Free, 'seed');
        $placement = $placements->create($admin, $cTopic->getId(), $content->getId(), 'Toplama Anlatimi', null, 0, 'seed', 'toplama-anlatimi-qna-rpt');
        $placements->publish($admin, $placement->getId(), 'seed');

        $assignments = static::getContainer()->get(QnaExpertAssignmentManager::class);
        self::assertInstanceOf(QnaExpertAssignmentManager::class, $assignments);
        $assignments->assign($sa->getId(), $expert->getId(), $subject->getId());

        $questions = static::getContainer()->get(QnaQuestionManager::class);
        $answers = static::getContainer()->get(QnaAnswerManager::class);
        self::assertInstanceOf(QnaQuestionManager::class, $questions);
        self::assertInstanceOf(QnaAnswerManager::class, $answers);
        $question = $questions->create($student, 'matematik-qna-rpt', 'sayilar-qna-rpt', 'toplama-qna-rpt', 'Iki sayinin toplami nasil bulunur?');
        $answers->recordAnswer($expert, $question->getId(), 'Once birler basamagini topla, sonra onlar basamagina gec.');

        $publications = static::getContainer()->get(QnaPublicPublicationManager::class);
        self::assertInstanceOf(QnaPublicPublicationManager::class, $publications);
        $draft = $publications->createDraft(
            $sa->getId(),
            $question->getId(),
            'Toplama islemi nasil yapilir',
            'Iki basamakli sayilar nasil toplanir?',
            'Basamak degerine dikkat ederek toplama yapilir.',
        );
        $published = $publications->publish($sa->getId(), $draft->publication->getId());

        $questionId = $question->getId()->toRfc4122();
        self::assertInstanceOf(Uuid::class, $question->getId());
        self::ensureKernelShutdown();

        return [
            'saEmail' => 'qna-rpt-sa@example.com',
            'adminEmail' => 'qna-rpt-admin@example.com',
            'teacherEmail' => 'qna-rpt-teacher@example.com',
            'expertEmail' => 'qna-rpt-expert@example.com',
            'studentEmail' => 'qna-rpt-student@example.com',
            'otherStudentEmail' => 'qna-rpt-other@example.com',
            'questionId' => $questionId,
            'publicSlug' => $published->publication->getSlug(),
            'publicTitle' => 'Toplama islemi nasil yapilir',
        ];
    }

    private function seedOutcome(User $sa, Subject $subject, string $prefix): CurriculumLearningOutcome
    {
        $programs = static::getContainer()->get(CurriculumProgramManager::class);
        $units = static::getContainer()->get(CurriculumUnitManager::class);
        $topics = static::getContainer()->get(CurriculumTopicManager::class);
        $outcomes = static::getContainer()->get(CurriculumLearningOutcomeManager::class);
        self::assertInstanceOf(CurriculumProgramManager::class, $programs);
        self::assertInstanceOf(CurriculumUnitManager::class, $units);
        self::assertInstanceOf(CurriculumTopicManager::class, $topics);
        self::assertInstanceOf(CurriculumLearningOutcomeManager::class, $outcomes);

        $program = $programs->createDraft($subject, $sa, GradeLevel::Grade1, $prefix.'_p', 'Program', '1.0', 'seed');
        $unit = $units->create($program, $sa, $prefix.'_u', 'Unit', 1, 'seed');
        $topic = $topics->createRoot($unit, $sa, $prefix.'_t', 'Topic', 1, 'seed');
        $outcome = $outcomes->create($topic, $sa, $prefix.'_lo', 'Outcome', 1, 'seed');
        $programs->publish($program, $sa, 'seed');

        return $outcome;
    }

    private function persistUser(string $email, UserRole $role, string $first, string $last): User
    {
        $factory = static::getContainer()->get(UserFactory::class);
        self::assertInstanceOf(UserFactory::class, $factory);
        $initial = $role->isPrivilegedBootstrapRole() ? UserRole::Teacher : $role;
        $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', $first, $last, $initial);
        $user->markEmailVerified(new \DateTimeImmutable('2026-01-01 00:00:00'));
        $user->transitionTo(UserStatus::Active);
        if ($initial !== $role) {
            $user->addGlobalRole($role);
        }
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        $users->save($user);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        \App\Tests\Support\SchoolListFixtures::completeTeacher($em, $user);

        return $user;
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

    private function newClient(): KernelBrowser
    {
        self::ensureKernelShutdown();

        return static::createClient();
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupDatabase();
        } finally {
            parent::tearDown();
        }
    }

    private function cleanupDatabase(): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $conn = $em->getConnection();
        $sm = $conn->createSchemaManager();
        QnaDbCleanup::deleteAll($conn);
        if ($sm->tablesExist(['user_notifications'])) {
            $conn->executeStatement('DELETE FROM user_notifications');
        }
        if ($sm->tablesExist(['catalog_topic_lessons'])) {
            $conn->executeStatement('DELETE FROM catalog_topic_lessons');
        }
        AccessEntitlementDbCleanup::deleteAll($conn);
        LearningContentDbCleanup::deleteLearningContents($conn);
        foreach (['catalog_topics', 'catalog_units', 'catalog_subjects', 'teacher_professional_profiles', 'student_profiles'] as $table) {
            if ($sm->tablesExist([$table])) {
                $conn->executeStatement('DELETE FROM '.$table);
            }
        }
        if ($sm->tablesExist(['curriculum_topics'])) {
            $conn->executeStatement('DELETE FROM curriculum_topics WHERE parent_id IS NOT NULL');
        }
        QuestionBankDbCleanup::deleteTables($conn, [
            'curriculum_learning_outcomes',
            'curriculum_topics',
            'curriculum_units',
            'curriculum_programs',
            'subjects',
        ]);
        if ($sm->tablesExist(['users'])) {
            $conn->executeStatement('DELETE FROM users');
        }
        self::ensureKernelShutdown();
    }
}
