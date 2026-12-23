<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Dto\StudentProfileRequest;
use App\Entity\CatalogTopic;
use App\Entity\CurriculumLearningOutcome;
use App\Entity\Subject;
use App\Entity\User;
use App\Enum\GradeLevel;
use App\Enum\LearningContentScope;
use App\Enum\LearningContentType;
use App\Enum\ResourceAccessClass;
use App\Enum\SecurityAuditAction;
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
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\UuidV7;

final class AdminQnaModerationControllerTest extends WebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanupDatabase();
    }

    public function testAnonymousAndUnauthorizedRolesAreRejectedFailClosed(): void
    {
        $seed = $this->seedWorld();
        $fakeId = (new UuidV7())->toRfc4122();

        $anon = $this->newClient();
        foreach ([
            ['GET', '/yonetim/bolum/soru-cevap/moderasyon'],
            ['GET', '/yonetim/bolum/soru-cevap/moderasyon/'.$fakeId],
            ['POST', '/yonetim/bolum/soru-cevap/moderasyon/'.$fakeId.'/gizle'],
            ['POST', '/yonetim/bolum/soru-cevap/moderasyon/'.$fakeId.'/geri-ac'],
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

            $denied->request('GET', '/yonetim/bolum/soru-cevap/moderasyon');
            self::assertResponseStatusCodeSame(403);
            $denied->request('GET', '/yonetim/bolum/soru-cevap/moderasyon/'.$seed['pendingQuestionId']);
            self::assertResponseStatusCodeSame(403);
            $denied->request('POST', '/yonetim/bolum/soru-cevap/moderasyon/'.$seed['pendingQuestionId'].'/gizle', [
                'moderation_reason' => 'Yetkisiz gizleme denemesi',
                'expected_visibility' => 'visible',
                'expected_version' => '0',
            ]);
            self::assertResponseStatusCodeSame(403);
            $denied->request('POST', '/yonetim/bolum/soru-cevap/moderasyon/'.$seed['pendingQuestionId'].'/geri-ac', [
                'moderation_reason' => 'Yetkisiz geri acma denemesi',
                'expected_visibility' => 'hidden',
                'expected_version' => '1',
            ]);
            self::assertResponseStatusCodeSame(403);
        }

        // Admin does not see Moderasyon menu link in sidebar.
        $adminClient = $this->newClient();
        $this->login($adminClient, $seed['adminEmail']);
        $adminClient->request('GET', '/yonetim');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('a[href="/yonetim/bolum/soru-cevap/moderasyon"]');
    }

    public function testSuperAdminHttpModerationWorkflowValidationStaleConflictPrivacyAndPagination(): void
    {
        $pendingToken = \sprintf('%s%s', 'Bekleyen', 'SoruToken');
        $reasonTokenA = \sprintf('%s%s', 'Mod', 'Gizli42');
        $answeredQToken = \sprintf('%s%s', 'Yanitli', 'SoruToken');
        $answeredAToken = \sprintf('%s%s', 'Yanitli', 'CevapToken');
        $reasonTokenB = \sprintf('%s%s', 'Gizli', 'B77');

        $seed = $this->seedWorld();
        $saClient = $this->newClient();
        $this->login($saClient, $seed['saEmail']);

        // Navigation menu entry under Soru-Cevap -> Moderasyon.
        $saClient->request('GET', '/yonetim');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#nav-group-qna a[href="/yonetim/bolum/soru-cevap"]');
        self::assertSelectorExists('#nav-group-qna a[href="/yonetim/bolum/soru-cevap/moderasyon"]');

        // Invalid filters & unknown ID -> 404.
        $saClient->request('GET', '/yonetim/bolum/soru-cevap/moderasyon', ['gorunurluk' => 'gecersiz']);
        self::assertResponseStatusCodeSame(404);
        $saClient->request('GET', '/yonetim/bolum/soru-cevap/moderasyon', ['ders' => 'not-a-uuid']);
        self::assertResponseStatusCodeSame(404);
        $saClient->request('GET', '/yonetim/bolum/soru-cevap/moderasyon/'.(new UuidV7())->toRfc4122());
        self::assertResponseStatusCodeSame(404);

        // Moderation list shows count, no-store, subject/visibility filters, and zero student/expert emails/names.
        $saClient->request('GET', '/yonetim/bolum/soru-cevap/moderasyon');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertResponseHeaderSame('Pragma', 'no-cache');
        self::assertSame('true', $saClient->getCrawler()->filter('#nav-group-qna .panel-nav-group__toggle')->attr('aria-expanded'));
        self::assertSelectorExists('#panel-sidebar a[href="/yonetim/bolum/soru-cevap/moderasyon"][aria-current="page"]');
        self::assertSelectorNotExists('#panel-sidebar a[href="/yonetim/bolum/soru-cevap"][aria-current="page"]');

        $listHtml = (string) $saClient->getResponse()->getContent();
        self::assertStringNotContainsString($seed['studentEmail'], $listHtml);
        self::assertStringNotContainsString($seed['expertEmail'], $listHtml);
        self::assertStringNotContainsString('OgrenciAd', $listHtml);
        self::assertStringNotContainsString('UzmanAd', $listHtml);

        // Filter by Fen subject -> shows only Fen question.
        $saClient->request('GET', '/yonetim/bolum/soru-cevap/moderasyon', ['ders' => $seed['otherSubjectId']]);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.aui-qna-mod-table', 'Fen Bilimleri');
        self::assertSelectorTextNotContains('.aui-qna-mod-table', 'Matematik');

        // Open expert client BEFORE hiding to capture a valid same-session pre-hide answer CSRF token.
        $expertClient = $this->newClient();
        $this->login($expertClient, $seed['expertEmail']);
        $preHideExpertCrawler = $expertClient->request('GET', '/calisma-alani/soru-cevap/'.$seed['pendingQuestionId']);
        self::assertResponseIsSuccessful();
        $staleExpertToken = (string) $preHideExpertCrawler->filter('form.ws-qna-form input[name="_token"]')->attr('value');

        $this->useClient($saClient);

        // Open pending Math question detail: XSS escaped, no student/expert PII, no-store.
        $detailPath = '/yonetim/bolum/soru-cevap/moderasyon/'.$seed['pendingQuestionId'];
        $crawler = $saClient->request('GET', $detailPath);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertResponseHeaderSame('Pragma', 'no-cache');
        $detailHtml = (string) $saClient->getResponse()->getContent();
        self::assertStringContainsString('&lt;script&gt;alert(&quot;mod_q&quot;)&lt;/script&gt;', $detailHtml);
        self::assertStringNotContainsString('<script>alert(', $detailHtml);
        self::assertStringNotContainsString($seed['studentEmail'], $detailHtml);
        self::assertStringNotContainsString($seed['expertEmail'], $detailHtml);
        self::assertStringNotContainsString('OgrenciAd', $detailHtml);

        $hideAction = (string) $crawler->filter('form.aui-qna-moderation-form')->attr('action');
        $hideToken = (string) $crawler->filter('form.aui-qna-moderation-form input[name="_token"]')->attr('value');

        // Keep an initial stale tab payload (v0, visible) before executing hide.
        $staleFormPayload = [
            '_token' => $hideToken,
            'expected_visibility' => 'visible',
            'expected_version' => '0',
            'moderation_reason' => 'Eski sekmeden gelen gizleme denemesi',
        ];

        // Bad CSRF -> 403.
        $saClient->request('POST', $hideAction, [
            '_token' => 'kotu-csrf',
            'expected_visibility' => 'visible',
            'expected_version' => '0',
            'moderation_reason' => 'Gecerli gerekce metni',
        ]);
        self::assertResponseStatusCodeSame(403);

        // Empty reason -> 422, no-store, state unchanged.
        $saClient->request('POST', $hideAction, [
            '_token' => $hideToken,
            'expected_visibility' => 'visible',
            'expected_version' => '0',
            'moderation_reason' => '   ',
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('[role="alert"]', 'Moderasyon gerekçesi boş olamaz.');

        // Too long reason (>500) -> 422.
        $saClient->request('POST', $hideAction, [
            '_token' => $hideToken,
            'expected_visibility' => 'visible',
            'expected_version' => '0',
            'moderation_reason' => str_repeat('g', 501),
        ]);
        self::assertResponseStatusCodeSame(422);

        // Valid hide POST -> 303 PRG, reason rendered escaped, state becomes Gizli.
        $hideReason = 'Uygunsuz icerik gerekcesi <script>alert("reason")</script> '.$reasonTokenA;
        $saClient->request('POST', $hideAction, [
            '_token' => $hideToken,
            'expected_visibility' => 'visible',
            'expected_version' => '0',
            'moderation_reason' => $hideReason,
        ]);
        self::assertResponseStatusCodeSame(303);
        $afterHideCrawler = $saClient->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('[data-testid="mod-visibility-badge"]', 'Gizli');
        self::assertSelectorTextContains('[data-testid="mod-answer-status-badge"]', 'Yanıt bekliyor');
        $afterHideHtml = (string) $saClient->getResponse()->getContent();
        self::assertStringContainsString('&lt;script&gt;alert(&quot;reason&quot;)&lt;/script&gt;', $afterHideHtml);
        self::assertStringNotContainsString('<script>alert("reason")', $afterHideHtml);

        // Stale form (v0, visible) submitted after hide -> 409 Conflict, no duplicate audit, version stays 1.
        $saClient->request('POST', $hideAction, $staleFormPayload);
        self::assertResponseStatusCodeSame(409);
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('[role="alert"]', 'güncellendi');

        // Overview (/yonetim/bolum/soru-cevap) still leaks zero question/answer/reason/student strings.
        $saClient->request('GET', '/yonetim/bolum/soru-cevap');
        self::assertResponseIsSuccessful();
        $overviewHtml = (string) $saClient->getResponse()->getContent();
        self::assertStringNotContainsString($reasonTokenA, $overviewHtml);
        self::assertStringNotContainsString($pendingToken, $overviewHtml);
        self::assertStringNotContainsString($answeredAToken, $overviewHtml);
        self::assertStringNotContainsString($seed['studentEmail'], $overviewHtml);

        // Expert queue excludes hidden question; detail/POST are opaque 404 (same as missing id).
        $this->useClient($expertClient);
        $expertClient->request('GET', '/calisma-alani/soru-cevap');
        self::assertResponseIsSuccessful();
        $expertQueueHtml = (string) $expertClient->getResponse()->getContent();
        self::assertStringNotContainsString($pendingToken, $expertQueueHtml);
        self::assertStringNotContainsString($reasonTokenA, $expertQueueHtml);

        $expertClient->request('GET', '/calisma-alani/soru-cevap/'.$seed['pendingQuestionId']);
        self::assertResponseStatusCodeSame(404);
        $expert404Html = (string) $expertClient->getResponse()->getContent();
        self::assertStringNotContainsString($pendingToken, $expert404Html);
        self::assertStringNotContainsString($reasonTokenA, $expert404Html);

        $expertClient->request('POST', '/calisma-alani/soru-cevap/'.$seed['pendingQuestionId'].'/yanitla', [
            '_token' => $staleExpertToken,
            'answer_text' => 'Gizli soruya eski form yaniti',
        ]);
        self::assertResponseStatusCodeSame(404);
        $expertPost404Html = (string) $expertClient->getResponse()->getContent();
        self::assertStringNotContainsString($pendingToken, $expertPost404Html);
        self::assertStringNotContainsString($reasonTokenA, $expertPost404Html);
        self::assertSame(1, (int) $this->getConnection()->fetchOne('SELECT COUNT(*) FROM qna_answers'));

        // Student owner sees Moderasyona alındı, NEVER hidden question text or admin reason; other student still 404.
        $studentClient = $this->newClient();
        $this->login($studentClient, $seed['studentEmail']);
        $studentClient->request('GET', '/ogrenci/soru-cevap');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Moderasyona alındı');
        $studentListHtml = (string) $studentClient->getResponse()->getContent();
        self::assertStringNotContainsString($pendingToken, $studentListHtml);
        self::assertStringNotContainsString($reasonTokenA, $studentListHtml);

        $studentClient->request('GET', '/ogrenci/soru-cevap/'.$seed['pendingQuestionId']);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Moderasyona alındı');
        $studentDetailHtml = (string) $studentClient->getResponse()->getContent();
        self::assertStringNotContainsString($pendingToken, $studentDetailHtml);
        self::assertStringNotContainsString($reasonTokenA, $studentDetailHtml);

        $otherStudentClient = $this->newClient();
        $this->login($otherStudentClient, $seed['otherStudentEmail']);
        $otherStudentClient->request('GET', '/ogrenci/soru-cevap/'.$seed['pendingQuestionId']);
        self::assertResponseStatusCodeSame(404);

        // SuperAdmin unhides pending question -> 303 PRG, visible again, returns to expert queue.
        $this->useClient($saClient);
        $unhideAction = (string) $afterHideCrawler->filter('form.aui-qna-moderation-form')->attr('action');
        $unhideToken = (string) $afterHideCrawler->filter('form.aui-qna-moderation-form input[name="_token"]')->attr('value');
        $saClient->request('POST', $unhideAction, [
            '_token' => $unhideToken,
            'expected_visibility' => 'hidden',
            'expected_version' => '1',
            'moderation_reason' => 'Kontrol tamamlandi geri acildi',
        ]);
        self::assertResponseStatusCodeSame(303);
        $saClient->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="mod-visibility-badge"]', 'Görünür');

        // Stale v0 hide form CANNOT silently overwrite hide(v1)->unhide(v2) decision!
        $saClient->request('POST', $hideAction, $staleFormPayload);
        self::assertResponseStatusCodeSame(409);

        // Chain B: Hide & unhide answered question via HTTP preserves answer & Yanıtlandı status.
        $ansCrawler = $saClient->request('GET', '/yonetim/bolum/soru-cevap/moderasyon/'.$seed['answeredQuestionId']);
        self::assertResponseIsSuccessful();
        $ansHideAction = (string) $ansCrawler->filter('form.aui-qna-moderation-form')->attr('action');
        $ansHideToken = (string) $ansCrawler->filter('form.aui-qna-moderation-form input[name="_token"]')->attr('value');

        $saClient->request('POST', $ansHideAction, [
            '_token' => $ansHideToken,
            'expected_visibility' => 'visible',
            'expected_version' => '0',
            'moderation_reason' => 'Yanitli soru gizleme gerekcesi '.$reasonTokenB,
        ]);
        self::assertResponseStatusCodeSame(303);
        $ansAfterHide = $saClient->followRedirect();
        self::assertSelectorTextContains('[data-testid="mod-visibility-badge"]', 'Gizli');
        self::assertSelectorTextContains('[data-testid="mod-answer-status-badge"]', 'Yanıtlandı');

        // Student sees hidden answered record as Moderasyona alındı without question OR answer text OR reason.
        $this->useClient($studentClient);
        $studentClient->request('GET', '/ogrenci/soru-cevap/'.$seed['answeredQuestionId']);
        self::assertResponseIsSuccessful();
        $hiddenAnsStudentHtml = (string) $studentClient->getResponse()->getContent();
        self::assertSelectorTextContains('body', 'Moderasyona alındı');
        self::assertStringNotContainsString($answeredQToken, $hiddenAnsStudentHtml);
        self::assertStringNotContainsString($answeredAToken, $hiddenAnsStudentHtml);
        self::assertStringNotContainsString($reasonTokenB, $hiddenAnsStudentHtml);

        // Expert detail on hidden answered question -> opaque 404 and zero answer/reason leaked.
        $this->useClient($expertClient);
        $expertClient->request('GET', '/calisma-alani/soru-cevap/'.$seed['answeredQuestionId']);
        self::assertResponseStatusCodeSame(404);
        $hiddenAnsExpertHtml = (string) $expertClient->getResponse()->getContent();
        self::assertStringNotContainsString($answeredAToken, $hiddenAnsExpertHtml);
        self::assertStringNotContainsString($reasonTokenB, $hiddenAnsExpertHtml);

        // Unhide answered question -> same answer and Yanıtlandı restored cleanly, no 2nd answer.
        $this->useClient($saClient);
        $ansUnhideAction = (string) $ansAfterHide->filter('form.aui-qna-moderation-form')->attr('action');
        $ansUnhideToken = (string) $ansAfterHide->filter('form.aui-qna-moderation-form input[name="_token"]')->attr('value');
        $saClient->request('POST', $ansUnhideAction, [
            '_token' => $ansUnhideToken,
            'expected_visibility' => 'hidden',
            'expected_version' => '1',
            'moderation_reason' => 'Yanitli soru geri acildi',
        ]);
        self::assertResponseStatusCodeSame(303);
        $saClient->followRedirect();
        self::assertSelectorTextContains('[data-testid="mod-visibility-badge"]', 'Görünür');
        self::assertSelectorTextContains('[data-testid="mod-answer-status-badge"]', 'Yanıtlandı');

        $this->useClient($studentClient);
        $studentClient->request('GET', '/ogrenci/soru-cevap/'.$seed['answeredQuestionId']);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Yanıtlandı');
        self::assertSelectorTextContains('[data-testid="sqna-answer-body"]', $answeredAToken);

        // Real DB pagination check: add 25 more questions (total 28 -> page 1=25, page 2=3).
        $this->seedExtraQuestions($seed['studentEmail'], 25);
        $this->useClient($saClient);
        $saClient->request('GET', '/yonetim/bolum/soru-cevap/moderasyon');
        self::assertResponseIsSuccessful();
        self::assertCount(25, $saClient->getCrawler()->filter('[data-qna-moderation-row]'));
        self::assertSelectorTextContains('.aui-pagination', 'Sayfa 1 / 2');

        $saClient->request('GET', '/yonetim/bolum/soru-cevap/moderasyon', ['page' => 2]);
        self::assertResponseIsSuccessful();
        self::assertCount(3, $saClient->getCrawler()->filter('[data-qna-moderation-row]'));
        self::assertSelectorTextContains('.aui-pagination', 'Sayfa 2 / 2');

        // Audit metadata never contains reason/text/email.
        $auditRows = $this->getConnection()->fetchFirstColumn(
            'SELECT metadata FROM security_audit_events WHERE action IN (:a1, :a2)',
            [
                'a1' => SecurityAuditAction::QnaQuestionHidden->value,
                'a2' => SecurityAuditAction::QnaQuestionUnhidden->value,
            ],
        );
        self::assertCount(4, $auditRows);
        foreach ($auditRows as $json) {
            self::assertIsString($json);
            self::assertStringNotContainsString($reasonTokenA, $json);
            self::assertStringNotContainsString($reasonTokenB, $json);
            self::assertStringNotContainsString($pendingToken, $json);
            self::assertStringNotContainsString($answeredAToken, $json);
            self::assertStringNotContainsString('@example.com', $json);
        }
    }

    /**
     * @return array{
     *     saEmail: string,
     *     adminEmail: string,
     *     moderatorEmail: string,
     *     teacherEmail: string,
     *     expertEmail: string,
     *     studentEmail: string,
     *     otherStudentEmail: string,
     *     otherSubjectId: string,
     *     pendingQuestionId: string,
     *     answeredQuestionId: string
     * }
     */
    private function seedWorld(): array
    {
        $this->cleanupDatabase();
        self::ensureKernelShutdown();
        self::bootKernel();

        $sa = $this->persistUser('qna-mod-sa@example.com', UserRole::SuperAdmin, 'Ust', 'Yonetici');
        $admin = $this->persistUser('qna-mod-admin@example.com', UserRole::Admin, 'Panel', 'Yonetici');
        $moderator = $this->persistUser('qna-mod-moderator@example.com', UserRole::Moderator, 'Mod', 'Kullanici');
        $teacher = $this->persistUser('qna-mod-teacher@example.com', UserRole::Teacher, 'Normal', 'Ogretmen');
        $expert = $this->persistUser('qna-mod-expert@example.com', UserRole::ExpertTeacher, 'UzmanAd', 'UzmanSoyad');
        $student = $this->persistUser('qna-mod-student@example.com', UserRole::Student, 'OgrenciAd', 'OgrenciSoyad');
        $otherStudent = $this->persistUser('qna-mod-other@example.com', UserRole::Student, 'DigerAd', 'DigerSoyad');

        $profiles = static::getContainer()->get(StudentProfileManager::class);
        self::assertInstanceOf(StudentProfileManager::class, $profiles);
        foreach ([$student, $otherStudent] as $st) {
            $dto = new StudentProfileRequest();
            $dto->gradeLevel = GradeLevel::Grade1;
            $profiles->completeOnboarding($st, $dto);
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            \App\Tests\Support\SchoolListFixtures::assignStudentSchool($em, $st);
        }

        $subjects = static::getContainer()->get(SubjectManager::class);
        self::assertInstanceOf(SubjectManager::class, $subjects);
        $math = $subjects->create($sa, 'qna_mod_math', 'Matematik', 'seed');
        $fen = $subjects->create($sa, 'qna_mod_fen', 'Fen Bilimleri', 'seed');

        $mathOutcome = $this->seedOutcome($sa, $math, 'qm_m');
        $fenOutcome = $this->seedOutcome($sa, $fen, 'qm_f');

        $catalog = static::getContainer()->get(CatalogWriteService::class);
        self::assertInstanceOf(CatalogWriteService::class, $catalog);

        $cMath = $catalog->createSubject(GradeLevel::Grade1, 'Matematik', null, 1, 'mod-mat');
        $catalog->assignCanonicalSubject($sa, $cMath->getId(), $math->getId(), 'seed');
        $catalog->publishSubject($cMath->getId());
        $uMath = $catalog->createUnit($cMath->getId(), 'Sayılar', null, 0, 'mod-say');
        $catalog->publishUnit($uMath->getId());
        $tMath = $catalog->createTopic($uMath->getId(), 'Toplama', null, 0, 15, 'mod-top');
        $catalog->publishTopic($tMath->getId());

        $cFen = $catalog->createSubject(GradeLevel::Grade1, 'Fen Bilimleri', null, 2, 'mod-fen');
        $catalog->assignCanonicalSubject($sa, $cFen->getId(), $fen->getId(), 'seed');
        $catalog->publishSubject($cFen->getId());
        $uFen = $catalog->createUnit($cFen->getId(), 'Madde', null, 0, 'mod-mad');
        $catalog->publishUnit($uFen->getId());
        $tFen = $catalog->createTopic($uFen->getId(), 'Haller', null, 0, 15, 'mod-hal');
        $catalog->publishTopic($tFen->getId());

        $this->publishFreeLesson($teacher, $admin, $math, $mathOutcome, $tMath, 'qm_lc_m');
        $this->publishFreeLesson($teacher, $admin, $fen, $fenOutcome, $tFen, 'qm_lc_f');

        $assignManager = static::getContainer()->get(QnaExpertAssignmentManager::class);
        $questionManager = static::getContainer()->get(QnaQuestionManager::class);
        $answerManager = static::getContainer()->get(QnaAnswerManager::class);
        self::assertInstanceOf(QnaExpertAssignmentManager::class, $assignManager);
        self::assertInstanceOf(QnaQuestionManager::class, $questionManager);
        self::assertInstanceOf(QnaAnswerManager::class, $answerManager);

        $assignManager->assign($sa->getId(), $expert->getId(), $math->getId());
        $pendingQ = $questionManager->create($student, 'mod-mat', 'mod-say', 'mod-top', '<script>alert("mod_q")</script> BekleyenSoruToken');
        $answeredQ = $questionManager->create($student, 'mod-mat', 'mod-say', 'mod-top', 'YanitliSoruToken sorusu');
        $answerManager->recordAnswer($expert, $answeredQ->getId(), 'YanitliCevapToken yaniti');
        $questionManager->create($student, 'mod-fen', 'mod-mad', 'mod-hal', 'FenBilimleriSoruToken');

        $pendingId = $pendingQ->getId()->toRfc4122();
        $answeredId = $answeredQ->getId()->toRfc4122();
        $otherSubjectId = $fen->getId()->toRfc4122();

        self::ensureKernelShutdown();

        return [
            'saEmail' => 'qna-mod-sa@example.com',
            'adminEmail' => 'qna-mod-admin@example.com',
            'moderatorEmail' => 'qna-mod-moderator@example.com',
            'teacherEmail' => 'qna-mod-teacher@example.com',
            'expertEmail' => 'qna-mod-expert@example.com',
            'studentEmail' => 'qna-mod-student@example.com',
            'otherStudentEmail' => 'qna-mod-other@example.com',
            'otherSubjectId' => $otherSubjectId,
            'pendingQuestionId' => $pendingId,
            'answeredQuestionId' => $answeredId,
        ];
    }

    private function seedExtraQuestions(string $studentEmail, int $count): void
    {
        if (!static::$booted) {
            self::bootKernel();
        }
        $users = static::getContainer()->get(UserRepository::class);
        $questionManager = static::getContainer()->get(QnaQuestionManager::class);
        self::assertInstanceOf(UserRepository::class, $users);
        self::assertInstanceOf(QnaQuestionManager::class, $questionManager);
        $student = $users->findOneByNormalizedEmail($studentEmail);
        self::assertInstanceOf(User::class, $student);
        for ($i = 1; $i <= $count; ++$i) {
            $questionManager->create($student, 'mod-mat', 'mod-say', 'mod-top', 'Ek sayfalama sorusu '.$i);
        }
    }

    private function publishFreeLesson(
        User $teacher,
        User $admin,
        Subject $subject,
        CurriculumLearningOutcome $outcome,
        CatalogTopic $topic,
        string $code,
    ): void {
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
            $code,
            'Ders '.$code,
            null,
            LearningContentDocument::paragraph('Anlatim '.$code),
            [['learningOutcome' => $outcome, 'isPrimary' => true]],
            'seed',
        );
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
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $conn = $em->getConnection();
        $sm = $conn->createSchemaManager();
        QnaDbCleanup::deleteAll($conn);
        if ($sm->tablesExist(['security_audit_events'])) {
            $conn->executeStatement(
                "DELETE FROM security_audit_events WHERE action IN ('qna_question_hidden', 'qna_question_unhidden')",
            );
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
