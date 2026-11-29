<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Dto\StudentProfileRequest;
use App\Dto\TeacherProfessionalProfileRequest;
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
use App\Service\StudentProfileManager;
use App\Service\SubjectManager;
use App\Service\TeacherProfessionalProfileManager;
use App\Service\UserFactory;
use App\Tests\Support\AccessEntitlementDbCleanup;
use App\Tests\Support\LearningContentDbCleanup;
use App\Tests\Support\QnaDbCleanup;
use App\Tests\Support\QuestionBankDbCleanup;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class QnaControllerTest extends WebTestCase
{
    public function testAnonymousRedirectsToLogin(): void
    {
        $client = static::createClient();
        foreach ([
            '/ogrenci/soru-cevap',
            '/ogrenci/soru-cevap/yeni',
            '/calisma-alani/soru-cevap',
            '/yonetim/bolum/soru-cevap',
        ] as $path) {
            $client->request('GET', $path);
            self::assertResponseRedirects('/giris');
        }
    }

    public function testStudentCreateValidationIsolationExpertFailClosedAndAdminReadonly(): void
    {
        $seed = $this->seedWorld();

        // 1. Student flow: topic page has slug link (no UUIDs), CSRF & validation enforced, PRG & HTML escape work.
        $studentClient = $this->newClient();
        $this->login($studentClient, $seed['studentEmail']);

        $studentClient->request('GET', $seed['topicPath']);
        self::assertResponseIsSuccessful();
        $topicHtml = (string) $studentClient->getResponse()->getContent();
        self::assertSelectorExists('a[href^="/ogrenci/soru-cevap/yeni?ders="]');
        self::assertDoesNotMatchRegularExpression('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', $topicHtml);

        $crawler = $studentClient->request('GET', '/ogrenci/soru-cevap/yeni?ders=matematik-qna&unite=sayilar-qna&konu=toplama-qna');
        self::assertResponseIsSuccessful();
        $token = (string) $crawler->filter('input[name="_token"]')->attr('value');

        // Bad CSRF -> 403
        $studentClient->request('POST', '/ogrenci/soru-cevap/yeni', [
            '_token' => 'gecersiz-csrf',
            'topic_key' => $seed['topicKey'],
            'question_text' => 'Gecerli uzunlukta soru metni.',
        ]);
        self::assertResponseStatusCodeSame(403);

        // Invalid topic -> 422
        $studentClient->request('POST', '/ogrenci/soru-cevap/yeni', [
            '_token' => $token,
            'topic_key' => 'yok/yok/yok',
            'question_text' => 'Gecerli uzunlukta soru metni.',
        ]);
        self::assertResponseStatusCodeSame(422);

        // Empty / whitespace -> 422
        $studentClient->request('POST', '/ogrenci/soru-cevap/yeni', [
            '_token' => $token,
            'topic_key' => $seed['topicKey'],
            'question_text' => "   \t\n ",
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[role="alert"]', 'Soru metni boş olamaz.');

        // Too long -> 422
        $studentClient->request('POST', '/ogrenci/soru-cevap/yeni', [
            '_token' => $token,
            'topic_key' => $seed['topicKey'],
            'question_text' => str_repeat('a', 2001),
        ]);
        self::assertResponseStatusCodeSame(422);

        // Valid POST -> 303 PRG to detail; HTML escaped; no script execution.
        $xssPayload = '<script>alert("xss")</script> Toplama sorusu '.str_repeat('uzunkelimesarmalama', 8);
        $studentClient->request('POST', '/ogrenci/soru-cevap/yeni', [
            '_token' => $token,
            'topic_key' => $seed['topicKey'],
            'question_text' => $xssPayload,
        ]);
        self::assertResponseStatusCodeSame(303);
        $studentClient->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('body', 'Yanıt bekliyor');
        $detailHtml = (string) $studentClient->getResponse()->getContent();
        self::assertStringContainsString('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;', $detailHtml);
        self::assertStringNotContainsString('<script>alert(', $detailHtml);

        $detailPath = $studentClient->getRequest()->getPathInfo();
        $questionId = basename($detailPath);

        $studentClient->request('GET', '/ogrenci/soru-cevap');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Toplama');
        self::assertSelectorTextContains('body', 'Yanıt bekliyor');

        // 2. Other student cannot read question detail (404) and sees empty list.
        $otherClient = $this->newClient();
        $this->login($otherClient, $seed['otherStudentEmail']);
        $otherClient->request('GET', '/ogrenci/soru-cevap');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Henüz gönderdiğin bir soru yok.');
        self::assertStringNotContainsString('uzunkelimesarmalama', (string) $otherClient->getResponse()->getContent());
        $otherClient->request('GET', $detailPath);
        self::assertResponseStatusCodeSame(404);

        // 3. Unauthorized workspace roles (Teacher, Moderator, Student, Admin) -> 403 on workspace Q&A & answer POST.
        foreach ([$seed['teacherEmail'], $seed['moderatorEmail'], $seed['studentEmail'], $seed['adminEmail']] as $email) {
            $denied = $this->newClient();
            $this->login($denied, $email);
            $denied->request('GET', '/calisma-alani/soru-cevap');
            self::assertResponseStatusCodeSame(403);
            $denied->request('GET', '/calisma-alani/soru-cevap/'.$questionId);
            self::assertResponseStatusCodeSame(403);
            $denied->request('POST', '/calisma-alani/soru-cevap/'.$questionId.'/yanitla', ['answer_text' => 'Deneme']);
            self::assertResponseStatusCodeSame(403);
        }

        // 4. ExpertTeacher (even with self-edited profile) sees fail-closed empty queue and gets 403 on detail/POST.
        $expertClient = $this->newClient();
        $this->login($expertClient, $seed['expertEmail']);
        $expertClient->request('GET', '/calisma-alani/soru-cevap');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorExists('#panel-sidebar a[href="/calisma-alani/soru-cevap"][aria-current="page"]');
        self::assertSelectorTextContains('body', 'Kapsamınızda görüntülenecek soru yok');
        self::assertStringNotContainsString('uzunkelimesarmalama', (string) $expertClient->getResponse()->getContent());

        $expertClient->request('GET', '/calisma-alani/soru-cevap/'.$questionId);
        self::assertResponseStatusCodeSame(403);
        $expertClient->request('POST', '/calisma-alani/soru-cevap/'.$questionId.'/yanitla', ['answer_text' => 'Yetkisiz yanit']);
        self::assertResponseStatusCodeSame(403);

        // 5. Admin (ROLE_ADMIN) and Expert are denied /yonetim/bolum/soru-cevap (403).
        foreach ([$seed['adminEmail'], $seed['expertEmail']] as $email) {
            $denied = $this->newClient();
            $this->login($denied, $email);
            $denied->request('GET', '/yonetim/bolum/soru-cevap');
            self::assertResponseStatusCodeSame(403);
        }

        // 6. SuperAdmin opens /yonetim/bolum/soru-cevap: read-only status + context, zero PII or question text.
        $saClient = $this->newClient();
        $this->login($saClient, $seed['saEmail']);
        $saClient->request('GET', '/yonetim');
        self::assertResponseIsSuccessful();
        $qnaLink = $saClient->getCrawler()->filter('a.admin-mini-link[href="/yonetim/bolum/soru-cevap"]');
        self::assertCount(1, $qnaLink);
        self::assertStringContainsString('Çalışıyor', $qnaLink->text());
        self::assertStringNotContainsString('Geliştirme aşamasında', $qnaLink->text());

        $saClient->request('GET', '/yonetim/bolum/soru-cevap');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('h1', 'Soru-cevap');
        self::assertSelectorTextContains('[data-metric="total"]', '1');
        self::assertSelectorTextContains('[data-metric="pending"]', '1');
        self::assertSelectorTextContains('[data-metric="answered"]', '0');
        self::assertSelectorTextContains('.admin-qna-overview-page__table', '1. sınıf · Matematik · Sayılar · Toplama');
        self::assertSelectorTextContains('.admin-qna-overview-page__table', 'Yanıt bekliyor');

        $adminHtml = (string) $saClient->getResponse()->getContent();
        self::assertStringNotContainsString($seed['studentEmail'], $adminHtml);
        self::assertStringNotContainsString('OgrenciAd', $adminHtml);
        self::assertStringNotContainsString('uzunkelimesarmalama', $adminHtml);
        self::assertStringNotContainsString('alert(', $adminHtml);
        self::assertSelectorNotExists('.admin-qna-overview-page form');
        self::assertSelectorNotExists('.admin-qna-overview-page textarea');
        self::assertSelectorNotExists('.admin-qna-overview-page button');
        self::assertStringNotContainsString('Yanıtı gönder', $adminHtml);
        self::assertStringNotContainsString('/yanitla', $adminHtml);
    }

    /**
     * @return array{
     *     saEmail: string,
     *     adminEmail: string,
     *     teacherEmail: string,
     *     moderatorEmail: string,
     *     expertEmail: string,
     *     studentEmail: string,
     *     otherStudentEmail: string,
     *     topicPath: string,
     *     topicKey: string
     * }
     */
    private function seedWorld(): array
    {
        self::ensureKernelShutdown();
        self::bootKernel();

        $sa = $this->persistUser('qna-http-sa@example.com', UserRole::SuperAdmin, 'Ust', 'Yonetici');
        $admin = $this->persistUser('qna-http-admin@example.com', UserRole::Admin, 'Panel', 'Yonetici');
        $teacher = $this->persistUser('qna-http-teacher@example.com', UserRole::Teacher, 'Normal', 'Ogretmen');
        $moderator = $this->persistUser('qna-http-mod@example.com', UserRole::Moderator, 'Mod', 'Kullanici');
        $expert = $this->persistUser('qna-http-expert@example.com', UserRole::ExpertTeacher, 'Uzman', 'Ogretmen');
        $student = $this->persistUser('qna-http-student@example.com', UserRole::Student, 'OgrenciAd', 'Soyad');
        $other = $this->persistUser('qna-http-other@example.com', UserRole::Student, 'DigerAd', 'Soyad');

        $profiles = static::getContainer()->get(StudentProfileManager::class);
        self::assertInstanceOf(StudentProfileManager::class, $profiles);
        foreach ([$student, $other] as $st) {
            $dto = new StudentProfileRequest();
            $dto->gradeLevel = GradeLevel::Grade1;
            $profiles->completeOnboarding($st, $dto);
        }

        $subjects = static::getContainer()->get(SubjectManager::class);
        self::assertInstanceOf(SubjectManager::class, $subjects);
        $subject = $subjects->create($sa, 'qna_http_math', 'Matematik', 'seed');

        // Expert claims Matematik via self-editable profile (must still stay fail-closed!).
        $profProfiles = static::getContainer()->get(TeacherProfessionalProfileManager::class);
        self::assertInstanceOf(TeacherProfessionalProfileManager::class, $profProfiles);
        $profReq = new TeacherProfessionalProfileRequest();
        $profReq->subject = $subject;
        $profReq->gradeLevels = [GradeLevel::Grade1];
        $profProfiles->save($expert, $profReq);

        $programs = static::getContainer()->get(CurriculumProgramManager::class);
        self::assertInstanceOf(CurriculumProgramManager::class, $programs);
        $units = static::getContainer()->get(CurriculumUnitManager::class);
        self::assertInstanceOf(CurriculumUnitManager::class, $units);
        $topics = static::getContainer()->get(CurriculumTopicManager::class);
        self::assertInstanceOf(CurriculumTopicManager::class, $topics);
        $outcomes = static::getContainer()->get(CurriculumLearningOutcomeManager::class);
        self::assertInstanceOf(CurriculumLearningOutcomeManager::class, $outcomes);

        $program = $programs->createDraft($subject, $sa, GradeLevel::Grade1, 'qna_http_p', 'Program', '1.0', 'seed');
        $unit = $units->create($program, $sa, 'qna_http_u', 'Unit', 1, 'seed');
        $topic = $topics->createRoot($unit, $sa, 'qna_http_t', 'Topic', 1, 'seed');
        $outcome = $outcomes->create($topic, $sa, 'qna_http_lo', 'Outcome', 1, 'seed');
        $programs->publish($program, $sa, 'seed');

        $catalog = static::getContainer()->get(CatalogWriteService::class);
        self::assertInstanceOf(CatalogWriteService::class, $catalog);
        $cSubject = $catalog->createSubject(GradeLevel::Grade1, 'Matematik', null, 1, 'matematik-qna');
        $catalog->assignCanonicalSubject($sa, $cSubject->getId(), $subject->getId(), 'seed');
        $catalog->publishSubject($cSubject->getId());
        $cUnit = $catalog->createUnit($cSubject->getId(), 'Sayılar', null, 0, 'sayilar-qna');
        $catalog->publishUnit($cUnit->getId());
        $cTopic = $catalog->createTopic($cUnit->getId(), 'Toplama', null, 0, 15, 'toplama-qna');
        $catalog->publishTopic($cTopic->getId());

        $contents = static::getContainer()->get(LearningContentManager::class);
        self::assertInstanceOf(LearningContentManager::class, $contents);
        $access = static::getContainer()->get(AccessPackageManager::class);
        self::assertInstanceOf(AccessPackageManager::class, $access);
        $placements = static::getContainer()->get(CatalogTopicLessonManager::class);
        self::assertInstanceOf(CatalogTopicLessonManager::class, $placements);

        $content = $contents->createDraft(
            $teacher,
            LearningContentScope::Platform,
            null,
            $subject,
            GradeLevel::Grade1,
            LearningContentType::TopicExplanation,
            'qna_http_lc',
            'Toplama Anlatimi',
            null,
            LearningContentDocument::paragraph('Toplama dersi'),
            [['learningOutcome' => $outcome, 'isPrimary' => true]],
            'seed',
        );
        $contents->submitForReview($content, $teacher, 'seed');
        $contents->publish($content, $admin, 'seed');
        $access->setLearningContentAccessPolicy($content, $admin, ResourceAccessClass::Free, 'seed');
        $placement = $placements->create($admin, $cTopic->getId(), $content->getId(), 'Toplama Anlatimi', null, 0, 'seed', 'toplama-anlatimi-qna');
        $placements->publish($admin, $placement->getId(), 'seed');

        self::ensureKernelShutdown();

        return [
            'saEmail' => 'qna-http-sa@example.com',
            'adminEmail' => 'qna-http-admin@example.com',
            'teacherEmail' => 'qna-http-teacher@example.com',
            'moderatorEmail' => 'qna-http-mod@example.com',
            'expertEmail' => 'qna-http-expert@example.com',
            'studentEmail' => 'qna-http-student@example.com',
            'otherStudentEmail' => 'qna-http-other@example.com',
            'topicPath' => '/ogrenci/dersler/matematik-qna/sayilar-qna/toplama-qna',
            'topicKey' => 'matematik-qna/sayilar-qna/toplama-qna',
        ];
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
            self::ensureKernelShutdown();
            self::bootKernel();
            /** @var EntityManagerInterface $em */
            $em = static::getContainer()->get(EntityManagerInterface::class);
            $conn = $em->getConnection();
            $sm = $conn->createSchemaManager();
            QnaDbCleanup::deleteAll($conn);
            if ($sm->tablesExist(['catalog_topic_lessons'])) {
                $conn->executeStatement('DELETE FROM catalog_topic_lessons');
            }
            AccessEntitlementDbCleanup::deleteAll($conn);
            LearningContentDbCleanup::deleteLearningContents($conn);
            foreach (['catalog_topics', 'catalog_units', 'catalog_subjects'] as $table) {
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
            foreach (['teacher_professional_profiles', 'student_profiles', 'users'] as $table) {
                if ($sm->tablesExist([$table])) {
                    $conn->executeStatement('DELETE FROM '.$table);
                }
            }
        } catch (\Throwable) {
        }
        parent::tearDown();
    }
}
