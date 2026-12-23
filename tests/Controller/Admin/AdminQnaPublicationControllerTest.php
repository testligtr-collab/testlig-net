<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Dto\StudentProfileRequest;
use App\Entity\CatalogTopic;
use App\Entity\CurriculumLearningOutcome;
use App\Entity\QnaQuestion;
use App\Entity\Subject;
use App\Entity\User;
use App\Enum\GradeLevel;
use App\Enum\LearningContentScope;
use App\Enum\LearningContentType;
use App\Enum\QnaQuestionScope;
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
use App\Service\Qna\QnaQuestionManager;
use App\Service\StudentProfileManager;
use App\Service\SubjectManager;
use App\Service\UserFactory;
use App\Tests\Support\AccessEntitlementDbCleanup;
use App\Tests\Support\LearningContentDbCleanup;
use App\Tests\Support\QnaDbCleanup;
use App\Tests\Support\QuestionBankDbCleanup;
use App\Time\UtcInstant;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\UuidV7;

final class AdminQnaPublicationControllerTest extends WebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanupDatabase();
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupDatabase();
        } finally {
            parent::tearDown();
        }
    }

    public function testAnonymousAndNonSuperAdminRolesAreDeniedEverywhere(): void
    {
        $seed = $this->seedWorld();
        $fakeId = (new UuidV7())->toRfc4122();

        $anon = $this->newClient();
        foreach ([
            ['GET', '/yonetim/bolum/soru-cevap/vitrin'],
            ['GET', '/yonetim/bolum/soru-cevap/vitrin/yeni'],
            ['GET', '/yonetim/bolum/soru-cevap/vitrin/'.$fakeId],
            ['GET', '/yonetim/bolum/soru-cevap/vitrin/'.$fakeId.'/vitrin-gorunumu'],
            ['POST', '/yonetim/bolum/soru-cevap/vitrin/yeni'],
            ['POST', '/yonetim/bolum/soru-cevap/vitrin/'.$fakeId.'/guncelle'],
            ['POST', '/yonetim/bolum/soru-cevap/vitrin/'.$fakeId.'/yayimla'],
            ['POST', '/yonetim/bolum/soru-cevap/vitrin/'.$fakeId.'/kaldir'],
        ] as [$method, $path]) {
            $anon->request($method, $path);
            self::assertResponseRedirects('/giris');
        }

        foreach ([
            $seed['adminEmail'],
            $seed['moderatorEmail'],
            $seed['expertEmail'],
            $seed['teacherEmail'],
            $seed['studentEmail'],
        ] as $deniedEmail) {
            $denied = $this->newClient();
            $this->login($denied, $deniedEmail);

            foreach ([
                '/yonetim/bolum/soru-cevap/vitrin',
                '/yonetim/bolum/soru-cevap/vitrin/yeni',
                '/yonetim/bolum/soru-cevap/vitrin/'.$fakeId,
                '/yonetim/bolum/soru-cevap/vitrin/'.$fakeId.'/vitrin-gorunumu',
            ] as $getPath) {
                $denied->request('GET', $getPath);
                self::assertResponseStatusCodeSame(403);
            }

            foreach ([
                ['/yonetim/bolum/soru-cevap/vitrin/yeni', ['question_id' => $seed['answeredId'], 'public_title' => 'Test', 'public_question_text' => 'Soru metni test', 'public_answer_text' => 'Yanit metni test']],
                ['/yonetim/bolum/soru-cevap/vitrin/'.$fakeId.'/guncelle', ['public_title' => 'Test', 'public_question_text' => 'Soru metni test', 'public_answer_text' => 'Yanit metni test', 'expected_version' => '0', 'expected_status' => 'draft']],
                ['/yonetim/bolum/soru-cevap/vitrin/'.$fakeId.'/yayimla', ['expected_version' => '0', 'expected_status' => 'draft']],
                ['/yonetim/bolum/soru-cevap/vitrin/'.$fakeId.'/kaldir', ['expected_version' => '1', 'expected_status' => 'published']],
            ] as [$postPath, $params]) {
                $denied->request('POST', $postPath, $params);
                self::assertResponseStatusCodeSame(403);
            }
        }

        // Normal Admin does not see Vitrin yayınları in sidebar.
        $adminClient = $this->newClient();
        $this->login($adminClient, $seed['adminEmail']);
        $adminClient->request('GET', '/yonetim');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('a[href="/yonetim/bolum/soru-cevap/vitrin"]');
    }

    public function testSuperAdminEditorialLifecycleValidationConflictsAndModerationIntegration(): void
    {
        $seed = $this->seedWorld();
        $sa = $this->newClient();
        $this->login($sa, $seed['saEmail']);

        // Menu entry and overview CTA exist; overview retains strict privacy boundary.
        $sa->request('GET', '/yonetim');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#nav-group-qna a[href="/yonetim/bolum/soru-cevap/vitrin"]');

        $sa->request('GET', '/yonetim/bolum/soru-cevap');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[href="/yonetim/bolum/soru-cevap/vitrin"]');
        $overviewHtml = (string) $sa->getResponse()->getContent();
        self::assertStringNotContainsString($seed['origQuestionToken'], $overviewHtml);
        self::assertStringNotContainsString($seed['origAnswerToken'], $overviewHtml);
        self::assertStringNotContainsString($seed['studentEmail'], $overviewHtml);

        // Publication list renders with active sidebar item and no-store cache headers.
        $sa->request('GET', '/yonetim/bolum/soru-cevap/vitrin');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorExists('#panel-sidebar a[href="/yonetim/bolum/soru-cevap/vitrin"][aria-current="page"]');

        // Invalid filters & unknown IDs -> 404.
        $sa->request('GET', '/yonetim/bolum/soru-cevap/vitrin', ['durum' => 'gecersiz']);
        self::assertResponseStatusCodeSame(404);
        $sa->request('GET', '/yonetim/bolum/soru-cevap/vitrin', ['ders' => 'bad']);
        self::assertResponseStatusCodeSame(404);
        $sa->request('GET', '/yonetim/bolum/soru-cevap/vitrin/'.(new UuidV7())->toRfc4122());
        self::assertResponseStatusCodeSame(404);

        // New draft form shows anonymization warning and NEVER pre-fills visitor inputs with original question/answer.
        $newCrawler = $sa->request('GET', '/yonetim/bolum/soru-cevap/vitrin/yeni', ['soru' => $seed['answeredId']]);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="qna-pub-anonymize-warning"]');
        self::assertSame('', (string) $newCrawler->filter('#qna-pub-title')->attr('value'));
        self::assertSame('', trim($newCrawler->filter('#qna-pub-question-text')->text()));
        self::assertSame('', trim($newCrawler->filter('#qna-pub-answer-text')->text()));
        self::assertSelectorTextContains('[data-testid="source-ref-question"]', $seed['origQuestionToken']);
        self::assertSelectorTextContains('[data-testid="source-ref-answer"]', $seed['origAnswerToken']);

        $createToken = (string) $newCrawler->filter('form[action="/yonetim/bolum/soru-cevap/vitrin/yeni"] input[name="_token"]')->attr('value');

        // Bad CSRF -> 403.
        $sa->request('POST', '/yonetim/bolum/soru-cevap/vitrin/yeni', [
            '_token' => 'invalid-token',
            'question_id' => $seed['answeredId'],
            'public_title' => 'Baslik Test',
            'public_question_text' => 'Anonim soru metni test',
            'public_answer_text' => 'Anonim yanit metni test',
        ]);
        self::assertResponseStatusCodeSame(403);

        // Empty fields -> 422.
        $sa->request('POST', '/yonetim/bolum/soru-cevap/vitrin/yeni', [
            '_token' => $createToken,
            'question_id' => $seed['answeredId'],
            'public_title' => '   ',
            'public_question_text' => 'Anonim soru metni test',
            'public_answer_text' => 'Anonim yanit metni test',
        ]);
        self::assertResponseStatusCodeSame(422);

        // Pending or institution question -> 422.
        foreach ([$seed['pendingId'], $seed['institutionId']] as $ineligibleId) {
            $sa->request('POST', '/yonetim/bolum/soru-cevap/vitrin/yeni', [
                '_token' => $createToken,
                'question_id' => $ineligibleId,
                'public_title' => 'Uygunsuz Kaynak Testi',
                'public_question_text' => 'Anonim soru metni yeterince uzun',
                'public_answer_text' => 'Anonim yanit metni yeterince uzun',
            ]);
            self::assertResponseStatusCodeSame(422);
        }

        // Create draft -> 303 PRG.
        $sa->request('POST', '/yonetim/bolum/soru-cevap/vitrin/yeni', [
            '_token' => $createToken,
            'question_id' => $seed['answeredId'],
            'public_title' => 'Çarpma İşleminde Sıra Önemi',
            'public_question_text' => 'EditoryalSoruCanary11 sade soru metni.',
            'public_answer_text' => 'EditoryalYanitCanary12 sade uzman yanıtı.',
        ]);
        self::assertResponseStatusCodeSame(303);
        $showCrawler = $sa->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="pub-status-badge"]', 'Taslak');

        $locationPath = (string) $sa->getRequest()->getPathInfo();
        preg_match('#/yonetim/bolum/soru-cevap/vitrin/([^/]+)#', $locationPath, $m);
        $pubId = $m[1] ?? '';
        self::assertNotSame('', $pubId);

        // Duplicate create on same source question -> 409 Conflict, still 1 DB row.
        $sa->request('POST', '/yonetim/bolum/soru-cevap/vitrin/yeni', [
            '_token' => $createToken,
            'question_id' => $seed['answeredId'],
            'public_title' => 'Yinelenen Kayit Denemesi',
            'public_question_text' => 'Editoryal soru metni tekrar',
            'public_answer_text' => 'Editoryal yanit metni tekrar',
        ]);
        self::assertResponseStatusCodeSame(409);
        self::assertSame(1, (int) $this->getConnection()->fetchOne('SELECT COUNT(*) FROM qna_public_publications'));

        // Preview works behind SuperAdmin gate with exact visitor text, while anonymous gets 404 on /soru-cevap/carpma-isleminde-sira-onemi.
        $previewCrawler = $sa->request('GET', '/yonetim/bolum/soru-cevap/vitrin/'.$pubId.'/vitrin-gorunumu');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('[data-testid="public-qna-detail"]', 'Çarpma İşleminde Sıra Önemi');
        self::assertSelectorTextContains('[data-testid="public-qna-question-text"]', 'EditoryalSoruCanary11');
        self::assertSelectorTextContains('[data-testid="public-qna-answer-text"]', 'EditoryalYanitCanary12');

        $anon = $this->newClient();
        $anon->request('GET', '/soru-cevap/carpma-isleminde-sira-onemi');
        self::assertResponseStatusCodeSame(404);
        $this->useClient($sa);

        // Capture v0 update form before publishing for stale-form conflict check later.
        $staleUpdateToken = (string) $showCrawler->filter('form[action="/yonetim/bolum/soru-cevap/vitrin/'.$pubId.'/guncelle"] input[name="_token"]')->attr('value');

        // Publish draft -> 303 PRG; visitor can now open /soru-cevap/carpma-isleminde-sira-onemi.
        $publishToken = (string) $showCrawler->filter('form[action="/yonetim/bolum/soru-cevap/vitrin/'.$pubId.'/yayimla"] input[name="_token"]')->attr('value');
        $sa->request('POST', '/yonetim/bolum/soru-cevap/vitrin/'.$pubId.'/yayimla', [
            '_token' => $publishToken,
            'expected_version' => '0',
            'expected_status' => 'draft',
        ]);
        self::assertResponseStatusCodeSame(303);
        $publishedShow = $sa->followRedirect();
        self::assertSelectorTextContains('[data-testid="pub-status-badge"]', 'Yayında');

        // Stale v0 form cannot overwrite v1 published record -> 409 Conflict.
        $sa->request('POST', '/yonetim/bolum/soru-cevap/vitrin/'.$pubId.'/guncelle', [
            '_token' => $staleUpdateToken,
            'expected_version' => '0',
            'expected_status' => 'draft',
            'public_title' => 'Eski Form Ezme Denemesi',
            'public_question_text' => 'Eski soru metni',
            'public_answer_text' => 'Eski yanit metni',
        ]);
        self::assertResponseStatusCodeSame(409);

        // Update editorial title while published -> URL slug remains /soru-cevap/carpma-isleminde-sira-onemi.
        $updateToken = (string) $publishedShow->filter('form[action="/yonetim/bolum/soru-cevap/vitrin/'.$pubId.'/guncelle"] input[name="_token"]')->attr('value');
        $sa->request('POST', '/yonetim/bolum/soru-cevap/vitrin/'.$pubId.'/guncelle', [
            '_token' => $updateToken,
            'expected_version' => '1',
            'expected_status' => 'published',
            'public_title' => 'Güncellenmiş Çarpma Başlığı',
            'public_question_text' => 'EditoryalSoruCanary11 güncel soru.',
            'public_answer_text' => 'EditoryalYanitCanary12 güncel yanıt.',
        ]);
        self::assertResponseStatusCodeSame(303);
        $sa->followRedirect();
        self::assertSelectorTextContains('.aui-qna-mod-dl a[href="/soru-cevap/carpma-isleminde-sira-onemi"]', '/soru-cevap/carpma-isleminde-sira-onemi');

        $this->useClient($anon);
        $anon->request('GET', '/soru-cevap/carpma-isleminde-sira-onemi');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Güncellenmiş Çarpma Başlığı');
        $this->useClient($sa);

        // Moderation hide on source withdraws showcase automatically; unhide does NOT auto-republish.
        $modCrawler = $sa->request('GET', '/yonetim/bolum/soru-cevap/moderasyon/'.$seed['answeredId']);
        $modHideToken = (string) $modCrawler->filter('form.aui-qna-moderation-form input[name="_token"]')->attr('value');
        $sa->request('POST', '/yonetim/bolum/soru-cevap/moderasyon/'.$seed['answeredId'].'/gizle', [
            '_token' => $modHideToken,
            'expected_visibility' => 'visible',
            'expected_version' => '0',
            'moderation_reason' => 'ModerasyonGizliCanary99',
        ]);
        self::assertResponseStatusCodeSame(303);

        $this->useClient($anon);
        $anon->request('GET', '/soru-cevap/carpma-isleminde-sira-onemi');
        self::assertResponseStatusCodeSame(404);
        $this->useClient($sa);

        // Unhide source -> publication remains Yayından kaldırıldı until SuperAdmin explicitly republishes.
        $modAfterHide = $sa->request('GET', '/yonetim/bolum/soru-cevap/moderasyon/'.$seed['answeredId']);
        $modUnhideToken = (string) $modAfterHide->filter('form.aui-qna-moderation-form input[name="_token"]')->attr('value');
        $sa->request('POST', '/yonetim/bolum/soru-cevap/moderasyon/'.$seed['answeredId'].'/geri-ac', [
            '_token' => $modUnhideToken,
            'expected_visibility' => 'hidden',
            'expected_version' => '1',
            'moderation_reason' => 'Kaynak geri acildi',
        ]);
        self::assertResponseStatusCodeSame(303);

        $this->useClient($anon);
        $anon->request('GET', '/soru-cevap/carpma-isleminde-sira-onemi');
        self::assertResponseStatusCodeSame(404);
        $this->useClient($sa);

        // Republish -> same URL is live again; explicit unpublish -> 404 again.
        $repubView = $sa->request('GET', '/yonetim/bolum/soru-cevap/vitrin/'.$pubId);
        self::assertSelectorTextContains('[data-testid="pub-status-badge"]', 'Yayından kaldırıldı');
        $repubToken = (string) $repubView->filter('form[action="/yonetim/bolum/soru-cevap/vitrin/'.$pubId.'/yayimla"] input[name="_token"]')->attr('value');
        $sa->request('POST', '/yonetim/bolum/soru-cevap/vitrin/'.$pubId.'/yayimla', [
            '_token' => $repubToken,
            'expected_version' => '3',
            'expected_status' => 'unpublished',
        ]);
        self::assertResponseStatusCodeSame(303);
        $afterRepub = $sa->followRedirect();
        self::assertSelectorTextContains('[data-testid="pub-status-badge"]', 'Yayında');

        $this->useClient($anon);
        $anon->request('GET', '/soru-cevap/carpma-isleminde-sira-onemi');
        self::assertResponseIsSuccessful();
        $this->useClient($sa);

        $unpubToken = (string) $afterRepub->filter('form[action="/yonetim/bolum/soru-cevap/vitrin/'.$pubId.'/kaldir"] input[name="_token"]')->attr('value');
        $sa->request('POST', '/yonetim/bolum/soru-cevap/vitrin/'.$pubId.'/kaldir', [
            '_token' => $unpubToken,
            'expected_version' => '4',
            'expected_status' => 'published',
        ]);
        self::assertResponseStatusCodeSame(303);

        $this->useClient($anon);
        $anon->request('GET', '/soru-cevap/carpma-isleminde-sira-onemi');
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @return array{
     *     saEmail: string,
     *     adminEmail: string,
     *     moderatorEmail: string,
     *     teacherEmail: string,
     *     expertEmail: string,
     *     studentEmail: string,
     *     answeredId: string,
     *     pendingId: string,
     *     institutionId: string,
     *     origQuestionToken: string,
     *     origAnswerToken: string
     * }
     */
    private function seedWorld(): array
    {
        self::ensureKernelShutdown();
        self::bootKernel();

        $sa = $this->persistUser('qna-pub-sa@example.com', UserRole::SuperAdmin, 'Ust', 'Yonetici');
        $admin = $this->persistUser('qna-pub-admin@example.com', UserRole::Admin, 'Panel', 'Yonetici');
        $moderator = $this->persistUser('qna-pub-mod@example.com', UserRole::Moderator, 'Mod', 'Kullanici');
        $teacher = $this->persistUser('qna-pub-teacher@example.com', UserRole::Teacher, 'Normal', 'Ogretmen');
        $expert = $this->persistUser('qna-pub-expert@example.com', UserRole::ExpertTeacher, 'CanaryUzmanAd', 'Soyad');
        $student = $this->persistUser('qna-pub-student@example.com', UserRole::Student, 'CanaryOgrenciAd', 'Soyad');

        $profiles = static::getContainer()->get(StudentProfileManager::class);
        self::assertInstanceOf(StudentProfileManager::class, $profiles);
        $dto = new StudentProfileRequest();
        $dto->gradeLevel = GradeLevel::Grade1;
        $profiles->completeOnboarding($student, $dto);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        \App\Tests\Support\SchoolListFixtures::assignStudentSchool($em, $student);

        $subjects = static::getContainer()->get(SubjectManager::class);
        self::assertInstanceOf(SubjectManager::class, $subjects);
        $math = $subjects->create($sa, 'qna_pub_math', 'Matematik', 'seed');
        $outcome = $this->seedOutcome($sa, $math, 'qp_m');

        $catalog = static::getContainer()->get(CatalogWriteService::class);
        self::assertInstanceOf(CatalogWriteService::class, $catalog);
        $cMath = $catalog->createSubject(GradeLevel::Grade1, 'Matematik', null, 1, 'pub-mat');
        $catalog->assignCanonicalSubject($sa, $cMath->getId(), $math->getId(), 'seed');
        $catalog->publishSubject($cMath->getId());
        $uMath = $catalog->createUnit($cMath->getId(), 'Sayılar', null, 0, 'pub-say');
        $catalog->publishUnit($uMath->getId());
        $tMath = $catalog->createTopic($uMath->getId(), 'Çarpma', null, 0, 15, 'pub-carp');
        $catalog->publishTopic($tMath->getId());

        $this->publishFreeLesson($teacher, $admin, $math, $outcome, $tMath, 'qp_lc');

        $assignManager = static::getContainer()->get(QnaExpertAssignmentManager::class);
        $questionManager = static::getContainer()->get(QnaQuestionManager::class);
        $answerManager = static::getContainer()->get(QnaAnswerManager::class);
        self::assertInstanceOf(QnaExpertAssignmentManager::class, $assignManager);
        self::assertInstanceOf(QnaQuestionManager::class, $questionManager);
        self::assertInstanceOf(QnaAnswerManager::class, $answerManager);

        $origQ = 'OrigSoruCanary01 Ahmet Yılmaz';
        $origA = 'OrigYanitCanary02 Öğretmen Notu';
        $assignManager->assign($sa->getId(), $expert->getId(), $math->getId());
        $answered = $questionManager->create($student, 'pub-mat', 'pub-say', 'pub-carp', $origQ);
        $answerManager->recordAnswer($expert, $answered->getId(), $origA);
        $pending = $questionManager->create($student, 'pub-mat', 'pub-say', 'pub-carp', 'Bekleyen soru metni');

        $instQ = QnaQuestion::ask(
            $student,
            $tMath,
            $uMath,
            $cMath,
            $math,
            GradeLevel::Grade1,
            QnaQuestionScope::Institution,
            'Kurum sorusu metni',
            new \DateTimeImmutable('now', UtcInstant::zone()),
        );
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->persist($instQ);
        $em->flush();

        $answeredId = $answered->getId()->toRfc4122();
        $pendingId = $pending->getId()->toRfc4122();
        $institutionId = $instQ->getId()->toRfc4122();

        self::ensureKernelShutdown();

        return [
            'saEmail' => 'qna-pub-sa@example.com',
            'adminEmail' => 'qna-pub-admin@example.com',
            'moderatorEmail' => 'qna-pub-mod@example.com',
            'teacherEmail' => 'qna-pub-teacher@example.com',
            'expertEmail' => 'qna-pub-expert@example.com',
            'studentEmail' => 'qna-pub-student@example.com',
            'answeredId' => $answeredId,
            'pendingId' => $pendingId,
            'institutionId' => $institutionId,
            'origQuestionToken' => 'OrigSoruCanary01',
            'origAnswerToken' => 'OrigYanitCanary02',
        ];
    }

    private function publishFreeLesson(User $teacher, User $admin, Subject $subject, CurriculumLearningOutcome $outcome, CatalogTopic $topic, string $code): void
    {
        $contents = static::getContainer()->get(LearningContentManager::class);
        $access = static::getContainer()->get(AccessPackageManager::class);
        $placements = static::getContainer()->get(CatalogTopicLessonManager::class);
        self::assertInstanceOf(LearningContentManager::class, $contents);
        self::assertInstanceOf(AccessPackageManager::class, $access);
        self::assertInstanceOf(CatalogTopicLessonManager::class, $placements);

        $content = $contents->createDraft($teacher, LearningContentScope::Platform, null, $subject, GradeLevel::Grade1, LearningContentType::TopicExplanation, $code, 'Ders '.$code, null, LearningContentDocument::paragraph('Anlatim '.$code), [['learningOutcome' => $outcome, 'isPrimary' => true]], 'seed');
        $contents->submitForReview($content, $teacher, 'seed');
        $contents->publish($content, $admin, 'seed');
        $access->setLearningContentAccessPolicy($content, $admin, ResourceAccessClass::Free, 'seed');
        $placement = $placements->create($admin, $topic->getId(), $content->getId(), 'Ders '.$code, null, 0, 'seed', $code.'-lesson');
        $placements->publish($admin, $placement->getId(), 'seed');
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

        $program = $programs->createDraft($subject, $sa, GradeLevel::Grade1, $prefix.'_p', 'Program '.$prefix, '1.0', 'seed');
        $unit = $units->create($program, $sa, $prefix.'_u', 'Unit '.$prefix, 1, 'seed');
        $topic = $topics->createRoot($unit, $sa, $prefix.'_t', 'Topic '.$prefix, 1, 'seed');
        $outcome = $outcomes->create($topic, $sa, $prefix.'_lo', 'Outcome '.$prefix, 1, 'seed');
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

    private function getConnection(): \Doctrine\DBAL\Connection
    {
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);

        return $em->getConnection();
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

    private function useClient(KernelBrowser $client): void
    {
        self::getClient($client);
    }

    private function cleanupDatabase(): void
    {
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
        foreach (['institutions', 'users'] as $table) {
            if ($sm->tablesExist([$table])) {
                $conn->executeStatement('DELETE FROM '.$table);
            }
        }
        self::ensureKernelShutdown();
    }
}
