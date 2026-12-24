<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Dto\StudentProfileRequest;
use App\Entity\CatalogTopic;
use App\Entity\CurriculumLearningOutcome;
use App\Entity\Subject;
use App\Entity\User;
use App\Enum\GradeLevel;
use App\Enum\LearningContentScope;
use App\Enum\LearningContentType;
use App\Enum\QnaPublicPublicationStatus;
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
use App\Service\Qna\QnaModerationManager;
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
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class PublicQnaControllerTest extends WebTestCase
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

    public function testEmptyStateHeadersHomepageLinkAndControlled404(): void
    {
        $client = static::createClient();

        // Homepage showcase Soru-Cevap card points to /soru-cevap.
        $homeCrawler = $client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $homeCrawler->filter('#soru-cevap a[href="/soru-cevap"]'));

        // Empty showcase renders clear Turkish empty state and strict no-store cache headers without setting cookies.
        $client->request('GET', '/soru-cevap');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertResponseHeaderSame('Pragma', 'no-cache');
        self::assertNull($client->getResponse()->headers->get('Set-Cookie'));
        self::assertSelectorTextContains('[data-testid="public-qna-empty"]', 'Henüz yayımlanmış soru-cevap yok.');

        // Non-existent slug -> controlled 404 with noindex and no-store cache headers.
        $client->request('GET', '/soru-cevap/olmayan-soru-kaydi');
        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertResponseHeaderSame('Pragma', 'no-cache');
        self::assertStringContainsString('noindex', (string) $client->getResponse()->headers->get('X-Robots-Tag'));
    }

    public function testCanaryPrivacyXssEscapingPaginationFilteringAndStatusHiding(): void
    {
        $seed = $this->seedRichWorld();
        self::ensureKernelShutdown();
        $client = static::createClient();

        // Page 1 shows 12 published items (14 published total -> page 1=12, page 2=2). Draft, unpublished, and hidden entries are absent.
        $p1Crawler = $client->request('GET', '/soru-cevap');
        self::assertResponseIsSuccessful();
        self::assertCount(12, $p1Crawler->filter('[data-testid="public-qna-card"]'));
        self::assertSelectorTextContains('.public-qna-pagination', 'Sayfa 1 / 2');

        $p1Html = (string) $client->getResponse()->getContent();
        self::assertCanaryPrivacy($p1Html, $seed);
        self::assertStringNotContainsString($seed['draftTitle'], $p1Html);
        self::assertStringNotContainsString($seed['unpublishedTitle'], $p1Html);
        self::assertStringNotContainsString($seed['hiddenTitle'], $p1Html);

        // Page 2 shows remaining 2 published items (newest item with XSS payload is on page 1, oldest on page 2).
        $p2Crawler = $client->request('GET', '/soru-cevap', ['sayfa' => 2]);
        self::assertResponseIsSuccessful();
        self::assertCount(2, $p2Crawler->filter('[data-testid="public-qna-card"]'));
        self::assertSelectorTextContains('.public-qna-pagination', 'Sayfa 2 / 2');
        $p2Html = (string) $client->getResponse()->getContent();
        self::assertCanaryPrivacy($p2Html, $seed);
        self::assertStringNotContainsString($seed['draftTitle'], $p2Html);
        self::assertStringNotContainsString($seed['unpublishedTitle'], $p2Html);
        self::assertStringNotContainsString($seed['hiddenTitle'], $p2Html);

        // Subject filter for Fen (only 1 published item) does not return draft/unpublished/hidden Math items; unknown subject returns empty.
        $fenCrawler = $client->request('GET', '/soru-cevap', ['ders' => $seed['fenSubjectSlug']]);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $fenCrawler->filter('[data-testid="public-qna-card"]'));
        self::assertSelectorTextContains('[data-testid="public-qna-card"]', $seed['fenPubTitle']);
        self::assertStringNotContainsString($seed['draftTitle'], (string) $client->getResponse()->getContent());

        // Search, grade and sort filters stay inside the published scope.
        $found = $client->request('GET', '/soru-cevap', ['q' => $seed['fenPubTitle']]);
        self::assertCount(1, $found->filter('[data-testid="public-qna-card"]'));
        $client->request('GET', '/soru-cevap', ['q' => $seed['draftTitle']]);
        self::assertSelectorExists('[data-testid="public-qna-empty"]');
        $client->request('GET', '/soru-cevap', ['q' => 'kesinlikle-yok-boyle-bir-soru']);
        self::assertSelectorTextContains('[data-testid="public-qna-empty"]', 'Süzgeçleri temizle');
        $graded = $client->request('GET', '/soru-cevap', ['ders' => $seed['fenSubjectSlug'], 'sinif' => '12', 'sirala' => 'eski']);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $graded->filter('[data-testid="public-qna-card"]'), 'Out-of-range grade is ignored.');

        $client->request('GET', '/soru-cevap', ['ders' => 'gizli-veya-olmayan-ders']);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="public-qna-empty"]', 'Henüz yayımlanmış soru-cevap yok.');

        // Detail page renders editorial copy + safely escaped plain text and zero private markers/UUIDs/metadata.
        $client->request('GET', '/soru-cevap/'.$seed['primarySlug']);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('h1', 'CANARY_PUB_TITLE_11');
        self::assertSelectorTextContains('[data-testid="public-qna-question-text"]', 'CANARY_PUB_QUESTION_12');
        self::assertSelectorTextContains('[data-testid="public-qna-answer-text"]', 'CANARY_PUB_ANSWER_13');

        $detailHtml = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('&lt;script&gt;alert(&quot;xss_pub&quot;)&lt;/script&gt;', $detailHtml);
        self::assertStringNotContainsString('<script>alert("xss_pub")</script>', $detailHtml);
        self::assertCanaryPrivacy($detailHtml, $seed);

        // Direct access to draft, unpublished, and hidden-source slugs returns 404 without leaking private markers.
        foreach ([$seed['draftSlug'], $seed['unpublishedSlug'], $seed['hiddenSlug']] as $blockedSlug) {
            $client->request('GET', '/soru-cevap/'.$blockedSlug);
            self::assertResponseStatusCodeSame(404);
            $errHtml = (string) $client->getResponse()->getContent();
            self::assertCanaryPrivacy($errHtml, $seed);
            self::assertStringNotContainsString($seed['draftTitle'], $errHtml);
            self::assertStringNotContainsString($seed['unpublishedTitle'], $errHtml);
            self::assertStringNotContainsString($seed['hiddenTitle'], $errHtml);
        }
    }

    /**
     * @param array<string, mixed> $seed
     */
    private static function assertCanaryPrivacy(string $html, array $seed): void
    {
        foreach ([
            $seed['origQuestionCanary'],
            $seed['origAnswerCanary'],
            $seed['studentNameCanary'],
            $seed['expertNameCanary'],
            $seed['studentEmail'],
            $seed['expertEmail'],
            $seed['modReasonCanary'],
            $seed['primaryQuestionId'],
            $seed['hiddenQuestionId'],
            $seed['draftQuestionId'],
            $seed['unpublishedQuestionId'],
        ] as $forbidden) {
            self::assertIsString($forbidden);
            self::assertStringNotContainsString($forbidden, $html);
        }
    }

    /**
     * @return array<string, string>
     */
    private function seedRichWorld(): array
    {
        self::ensureKernelShutdown();
        self::bootKernel();

        $sa = $this->persistUser('pubq-sa@example.com', UserRole::SuperAdmin, 'SaAd', 'SaSoyad');
        $admin = $this->persistUser('pubq-admin@example.com', UserRole::Admin, 'AdminAd', 'AdminSoyad');
        $teacher = $this->persistUser('pubq-teacher@example.com', UserRole::Teacher, 'OgretmenAd', 'Soyad');
        $expert = $this->persistUser('canary_expert_96@example.com', UserRole::ExpertTeacher, 'CANARY_EXPERT_AD_94', 'Soyad');
        $student = $this->persistUser('canary_student_95@example.com', UserRole::Student, 'CANARY_STUDENT_AD_93', 'Soyad');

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
        $math = $subjects->create($sa, 'pubq_math', 'Matematik', 'seed');
        $fen = $subjects->create($sa, 'pubq_fen', 'Fen Bilimleri', 'seed');

        $mOut = $this->seedOutcome($sa, $math, 'pqm');
        $fOut = $this->seedOutcome($sa, $fen, 'pqf');

        $catalog = static::getContainer()->get(CatalogWriteService::class);
        self::assertInstanceOf(CatalogWriteService::class, $catalog);

        $cMath = $catalog->createSubject(GradeLevel::Grade1, 'Matematik', null, 1, 'pq-mat');
        $catalog->assignCanonicalSubject($sa, $cMath->getId(), $math->getId(), 'seed');
        $catalog->publishSubject($cMath->getId());
        $uMath = $catalog->createUnit($cMath->getId(), 'Sayılar', null, 0, 'pq-say');
        $catalog->publishUnit($uMath->getId());
        $tMath = $catalog->createTopic($uMath->getId(), 'Toplama', null, 0, 15, 'pq-top');
        $catalog->publishTopic($tMath->getId());

        $cFen = $catalog->createSubject(GradeLevel::Grade1, 'Fen Bilimleri', null, 2, 'pq-fen');
        $catalog->assignCanonicalSubject($sa, $cFen->getId(), $fen->getId(), 'seed');
        $catalog->publishSubject($cFen->getId());
        $uFen = $catalog->createUnit($cFen->getId(), 'Canlılar', null, 0, 'pq-can');
        $catalog->publishUnit($uFen->getId());
        $tFen = $catalog->createTopic($uFen->getId(), 'Bitkiler', null, 0, 15, 'pq-bit');
        $catalog->publishTopic($tFen->getId());

        $this->publishFreeLesson($teacher, $admin, $math, $mOut, $tMath, 'pq_lcm');
        $this->publishFreeLesson($teacher, $admin, $fen, $fOut, $tFen, 'pq_lcf');

        $assignManager = static::getContainer()->get(QnaExpertAssignmentManager::class);
        $questionManager = static::getContainer()->get(QnaQuestionManager::class);
        $answerManager = static::getContainer()->get(QnaAnswerManager::class);
        $pubManager = static::getContainer()->get(QnaPublicPublicationManager::class);
        $modManager = static::getContainer()->get(QnaModerationManager::class);
        self::assertInstanceOf(QnaExpertAssignmentManager::class, $assignManager);
        self::assertInstanceOf(QnaQuestionManager::class, $questionManager);
        self::assertInstanceOf(QnaAnswerManager::class, $answerManager);
        self::assertInstanceOf(QnaPublicPublicationManager::class, $pubManager);
        self::assertInstanceOf(QnaModerationManager::class, $modManager);

        $assignManager->assign($sa->getId(), $expert->getId(), $math->getId());
        $assignManager->assign($sa->getId(), $expert->getId(), $fen->getId());

        $origQCanary = 'CANARY_ORIG_QUESTION_91 özel detay';
        $origACanary = 'CANARY_ORIG_ANSWER_92 özel yanıt';
        $modReasonCanary = 'CANARY_MOD_REASON_97 gizli gerekçe';

        // 13 published Math items (index 13 is the newest primary item with XSS & editorial canaries).
        $primarySlug = '';
        $primaryQuestionId = '';
        for ($i = 1; $i <= 13; ++$i) {
            $q = $questionManager->create($student, 'pq-mat', 'pq-say', 'pq-top', $origQCanary.' #'.$i);
            $answerManager->recordAnswer($expert, $q->getId(), $origACanary.' #'.$i);
            $title = 13 === $i
                ? 'CANARY_PUB_TITLE_11 <script>alert("xss_pub")</script>'
                : \sprintf('Matematik Vitrin Örneği %02d', $i);
            $qText = 13 === $i
                ? 'CANARY_PUB_QUESTION_12 <script>alert("xss_pub")</script> sade soru.'
                : 'Sadeleştirilmiş soru içeriği #'.$i;
            $aText = 13 === $i
                ? 'CANARY_PUB_ANSWER_13 <script>alert("xss_pub")</script> sade yanıt.'
                : 'Sadeleştirilmiş uzman yanıtı #'.$i;

            $draft = $pubManager->createDraft($sa->getId(), $q->getId(), $title, $qText, $aText);
            $pubManager->publish($sa->getId(), $draft->publication->getId(), 0, QnaPublicPublicationStatus::Draft);
            if (13 === $i) {
                $primarySlug = $draft->publication->getSlug();
                $primaryQuestionId = $q->getId()->toRfc4122();
            }
        }

        // 1 published Fen item (14 published total).
        $fenQ = $questionManager->create($student, 'pq-fen', 'pq-can', 'pq-bit', $origQCanary.' Fen');
        $answerManager->recordAnswer($expert, $fenQ->getId(), $origACanary.' Fen');
        $fenPub = $pubManager->createDraft($sa->getId(), $fenQ->getId(), 'Fen Bitkiler Vitrin Başlığı', 'Bitkiler nasıl besin üretir?', 'Fotosentez ile ışık enerjisi kullanarak besin üretirler.');
        $pubManager->publish($sa->getId(), $fenPub->publication->getId(), 0, QnaPublicPublicationStatus::Draft);

        // 1 Draft, 1 Explicitly Unpublished, 1 Source-Hidden entry (none may leak publicly).
        $draftQ = $questionManager->create($student, 'pq-mat', 'pq-say', 'pq-top', $origQCanary.' Draft');
        $answerManager->recordAnswer($expert, $draftQ->getId(), $origACanary.' Draft');
        $draftPub = $pubManager->createDraft($sa->getId(), $draftQ->getId(), 'TASLAK_GIZLI_BASLIK_41', 'Taslak soru metni gizli', 'Taslak yanit metni gizli');

        $unpubQ = $questionManager->create($student, 'pq-mat', 'pq-say', 'pq-top', $origQCanary.' Unpub');
        $answerManager->recordAnswer($expert, $unpubQ->getId(), $origACanary.' Unpub');
        $unpub = $pubManager->createDraft($sa->getId(), $unpubQ->getId(), 'KALDIRILMIS_BASLIK_42', 'Kaldirilmis soru metni', 'Kaldirilmis yanit metni');
        $pubManager->publish($sa->getId(), $unpub->publication->getId(), 0, QnaPublicPublicationStatus::Draft);
        $pubManager->unpublish($sa->getId(), $unpub->publication->getId(), 1, QnaPublicPublicationStatus::Published);

        $hiddenQ = $questionManager->create($student, 'pq-mat', 'pq-say', 'pq-top', $origQCanary.' Hidden');
        $answerManager->recordAnswer($expert, $hiddenQ->getId(), $origACanary.' Hidden');
        $hiddenPub = $pubManager->createDraft($sa->getId(), $hiddenQ->getId(), 'KAYNAK_GIZLI_BASLIK_43', 'Gizlenen kaynak soru metni', 'Gizlenen kaynak yanit metni');
        $pubManager->publish($sa->getId(), $hiddenPub->publication->getId(), 0, QnaPublicPublicationStatus::Draft);
        $modManager->hide($sa->getId(), $hiddenQ->getId(), $modReasonCanary);

        return [
            'fenSubjectSlug' => $fen->getSlug(),
            'fenPubTitle' => 'Fen Bitkiler Vitrin Başlığı',
            'primarySlug' => $primarySlug,
            'primaryQuestionId' => $primaryQuestionId,
            'draftTitle' => 'TASLAK_GIZLI_BASLIK_41',
            'draftSlug' => $draftPub->publication->getSlug(),
            'draftQuestionId' => $draftQ->getId()->toRfc4122(),
            'unpublishedTitle' => 'KALDIRILMIS_BASLIK_42',
            'unpublishedSlug' => $unpub->publication->getSlug(),
            'unpublishedQuestionId' => $unpubQ->getId()->toRfc4122(),
            'hiddenTitle' => 'KAYNAK_GIZLI_BASLIK_43',
            'hiddenSlug' => $hiddenPub->publication->getSlug(),
            'hiddenQuestionId' => $hiddenQ->getId()->toRfc4122(),
            'origQuestionCanary' => $origQCanary,
            'origAnswerCanary' => $origACanary,
            'studentNameCanary' => 'CANARY_STUDENT_AD_93',
            'expertNameCanary' => 'CANARY_EXPERT_AD_94',
            'studentEmail' => 'canary_student_95@example.com',
            'expertEmail' => 'canary_expert_96@example.com',
            'modReasonCanary' => $modReasonCanary,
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
        if ($sm->tablesExist(['users'])) {
            $conn->executeStatement('DELETE FROM users');
        }
        self::ensureKernelShutdown();
    }
}
