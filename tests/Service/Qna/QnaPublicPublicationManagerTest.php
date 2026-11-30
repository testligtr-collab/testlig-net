<?php

declare(strict_types=1);

namespace App\Tests\Service\Qna;

use App\Dto\PublicQnaShowcaseCard;
use App\Dto\PublicQnaShowcaseDetail;
use App\Dto\PublicQnaShowcasePage;
use App\Dto\PublicQnaSubjectFilterOption;
use App\Dto\StudentProfileRequest;
use App\Entity\CatalogSubject;
use App\Entity\CatalogTopic;
use App\Entity\CatalogUnit;
use App\Entity\CurriculumLearningOutcome;
use App\Entity\Institution;
use App\Entity\QnaPublicPublication;
use App\Entity\QnaQuestion;
use App\Entity\Subject;
use App\Entity\User;
use App\Enum\GradeLevel;
use App\Enum\LearningContentScope;
use App\Enum\LearningContentType;
use App\Enum\QnaPublicPublicationStatus;
use App\Enum\QnaQuestionScope;
use App\Enum\QnaQuestionVisibility;
use App\Enum\ResourceAccessClass;
use App\Enum\SecurityAuditAction;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Exception\QnaException;
use App\LearningContent\Content\LearningContentDocument;
use App\Repository\QnaPublicPublicationRepository;
use App\Repository\UserRepository;
use App\Service\AccessPackageManager;
use App\Service\CatalogTopicLessonManager;
use App\Service\CatalogWriteService;
use App\Service\CurriculumLearningOutcomeManager;
use App\Service\CurriculumProgramManager;
use App\Service\CurriculumTopicManager;
use App\Service\CurriculumUnitManager;
use App\Service\InstitutionManager;
use App\Service\LearningContentManager;
use App\Service\Qna\PublicQnaShowcaseQuery;
use App\Service\Qna\QnaAnswerManager;
use App\Service\Qna\QnaExpertAssignmentManager;
use App\Service\Qna\QnaModerationManager;
use App\Service\Qna\QnaPublicPublicationManager;
use App\Service\Qna\QnaQuestionManager;
use App\Service\Qna\QnaText;
use App\Service\StudentProfileManager;
use App\Service\SubjectManager;
use App\Service\UserFactory;
use App\Tests\Support\AccessEntitlementDbCleanup;
use App\Tests\Support\LearningContentDbCleanup;
use App\Tests\Support\QnaDbCleanup;
use App\Tests\Support\QuestionBankDbCleanup;
use App\Time\UtcInstant;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class QnaPublicPublicationManagerTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $this->em = $em;
        $this->cleanup();
    }

    protected function tearDown(): void
    {
        $this->cleanup();
        parent::tearDown();
    }

    public function testAuthorizationInputAndSourceEligibilityGates(): void
    {
        $world = $this->seedWorld('pub_gates');
        $questionManager = static::getContainer()->get(QnaQuestionManager::class);
        $assignmentManager = static::getContainer()->get(QnaExpertAssignmentManager::class);
        $answerManager = static::getContainer()->get(QnaAnswerManager::class);
        $moderationManager = static::getContainer()->get(QnaModerationManager::class);
        $publicationManager = static::getContainer()->get(QnaPublicPublicationManager::class);
        self::assertInstanceOf(QnaQuestionManager::class, $questionManager);
        self::assertInstanceOf(QnaExpertAssignmentManager::class, $assignmentManager);
        self::assertInstanceOf(QnaAnswerManager::class, $answerManager);
        self::assertInstanceOf(QnaModerationManager::class, $moderationManager);
        self::assertInstanceOf(QnaPublicPublicationManager::class, $publicationManager);

        $assignmentManager->assign($world['sa']->getId(), $world['expert']->getId(), $world['subject']->getId());

        $pendingQ = $questionManager->create($world['student'], $world['catalogSubject']->getSlug(), $world['catalogUnit']->getSlug(), $world['catalogTopic']->getSlug(), 'Yanitsiz bekleme sorusu');
        $answeredHiddenQ = $questionManager->create($world['student'], $world['catalogSubject']->getSlug(), $world['catalogUnit']->getSlug(), $world['catalogTopic']->getSlug(), 'Gizlenecek yanitli soru');
        $answerManager->recordAnswer($world['expert'], $answeredHiddenQ->getId(), 'Uzmanin gizlenecek cevabi');
        $moderationManager->hide($world['sa']->getId(), $answeredHiddenQ->getId(), 'Moderasyonla gizlendi');

        $answeredVisibleQ = $questionManager->create($world['student'], $world['catalogSubject']->getSlug(), $world['catalogUnit']->getSlug(), $world['catalogTopic']->getSlug(), 'Uygun yanitli soru');
        $answerManager->recordAnswer($world['expert'], $answeredVisibleQ->getId(), 'Uygun uzman yaniti');

        // Institution-scoped answered question (must be rejected for public showcase).
        $institutions = static::getContainer()->get(InstitutionManager::class);
        self::assertInstanceOf(InstitutionManager::class, $institutions);
        $institution = $institutions->create($world['sa'], 'Test Okul', 'test_okul_pub', 'seed');
        $instQuestion = QnaQuestion::ask(
            $world['student'],
            $institution,
            $world['subject'],
            $world['catalogSubject'],
            $world['catalogUnit'],
            $world['catalogTopic'],
            GradeLevel::Grade1,
            QnaQuestionScope::Institution,
            'Kurum ici soru metni',
            UtcInstant::now(),
        );
        $this->em->persist($instQuestion);
        $this->em->flush();

        // Non-SuperAdmin + unverified SuperAdmin must be rejected.
        $unverifiedSa = $this->createUser('pub-unver-sa@example.com', UserRole::SuperAdmin, verified: false);
        foreach ([$world['admin'], $world['moderator'], $world['expert'], $world['teacher'], $world['student'], $unverifiedSa] as $denied) {
            try {
                $publicationManager->createDraft(
                    $denied->getId(),
                    $answeredVisibleQ->getId(),
                    'Gecerli Baslik',
                    'Anonim soru metni en az on karakter',
                    'Anonim yanit metni en az on karakter',
                );
                self::fail('Non-SuperAdmin must not manage showcase publications.');
            } catch (QnaException $e) {
                self::assertSame(QnaException::REASON_UNAUTHORIZED, $e->getReason());
            }
        }

        // Validation errors: empty, whitespace, too short, control chars, exceeding max.
        foreach (['', '   ', 'kisa', "ctrl\x07title", str_repeat('a', 181)] as $badTitle) {
            try {
                QnaText::publicTitle($badTitle);
                self::fail('Invalid title expected.');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
        try {
            $publicationManager->createDraft(
                $world['sa']->getId(),
                $answeredVisibleQ->getId(),
                '   ',
                'Anonim soru metni gecerli',
                'Anonim yanit metni gecerli',
            );
            self::fail('Empty title must fail.');
        } catch (QnaException $e) {
            self::assertSame(QnaException::REASON_INVALID_PUBLICATION_INPUT, $e->getReason());
        }

        // Pending, hidden, and institution questions must be rejected.
        foreach ([$pendingQ, $answeredHiddenQ, $instQuestion] as $ineligible) {
            try {
                $publicationManager->createDraft(
                    $world['sa']->getId(),
                    $ineligible->getId(),
                    'Uygun Olmayan Kaynak Baslik',
                    'Anonim soru metni en az on karakter',
                    'Anonim yanit metni en az on karakter',
                );
                self::fail('Ineligible source must fail.');
            } catch (QnaException $e) {
                self::assertSame(QnaException::REASON_SOURCE_NOT_ELIGIBLE, $e->getReason());
            }
        }
    }

    public function testLifecycleSlugStabilityStaleConflictModerationTieAndAuditPrivacy(): void
    {
        $world = $this->seedWorld('pub_flow');
        $questionManager = static::getContainer()->get(QnaQuestionManager::class);
        $assignmentManager = static::getContainer()->get(QnaExpertAssignmentManager::class);
        $answerManager = static::getContainer()->get(QnaAnswerManager::class);
        $moderationManager = static::getContainer()->get(QnaModerationManager::class);
        $publicationManager = static::getContainer()->get(QnaPublicPublicationManager::class);
        $showcaseQuery = static::getContainer()->get(PublicQnaShowcaseQuery::class);
        self::assertInstanceOf(QnaQuestionManager::class, $questionManager);
        self::assertInstanceOf(QnaExpertAssignmentManager::class, $assignmentManager);
        self::assertInstanceOf(QnaAnswerManager::class, $answerManager);
        self::assertInstanceOf(QnaModerationManager::class, $moderationManager);
        self::assertInstanceOf(QnaPublicPublicationManager::class, $publicationManager);
        self::assertInstanceOf(PublicQnaShowcaseQuery::class, $showcaseQuery);

        $assignmentManager->assign($world['sa']->getId(), $world['expert']->getId(), $world['subject']->getId());
        $origQuestion = 'OrijinalOgrenciSorusu81 GizliAd82';
        $origAnswer = 'OrijinalUzmanYaniti83 GizliUzman84';
        $q = $questionManager->create(
            $world['student'],
            $world['catalogSubject']->getSlug(),
            $world['catalogUnit']->getSlug(),
            $world['catalogTopic']->getSlug(),
            $origQuestion,
        );
        $answerManager->recordAnswer($world['expert'], $q->getId(), $origAnswer);

        $pubTitle = 'Kesirlerde Çıkarma Nasıl Yapılır';
        $pubQ = 'EditoryalSoruMetni85 sadeleştirilmiş anlatım.';
        $pubA = 'EditoryalYanitMetni86 adım adım çözüm.';

        $created = $publicationManager->createDraft($world['sa']->getId(), $q->getId(), $pubTitle, $pubQ, $pubA);
        $pub = $created->publication;
        $initialSlug = $pub->getSlug();
        self::assertSame('kesirlerde-cikarma-nasil-yapilir', $initialSlug);
        self::assertSame(QnaPublicPublicationStatus::Draft, $pub->getStatus());
        self::assertSame(0, $pub->getVersion());

        // Second draft for same source question must fail and produce no second record.
        try {
            $publicationManager->createDraft($world['sa']->getId(), $q->getId(), 'Ikinci Baslik', 'Ikinci soru metni yeterince uzun', 'Ikinci yanit metni yeterince uzun');
            self::fail('Duplicate showcase record must be rejected.');
        } catch (QnaException $e) {
            self::assertSame(QnaException::REASON_PUBLICATION_ALREADY_EXISTS, $e->getReason());
        }
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM qna_public_publications'));

        // Draft cannot be unpublished and is invisible to public showcase query.
        self::assertSame(0, $showcaseQuery->listPublished()->total);
        self::assertNull($showcaseQuery->findPublishedBySlug($initialSlug));
        try {
            $publicationManager->unpublish($world['sa']->getId(), $pub->getId(), 0, QnaPublicPublicationStatus::Draft);
            self::fail('Draft cannot transition directly to unpublished.');
        } catch (QnaException $e) {
            self::assertSame(QnaException::REASON_INVALID_PUBLICATION_TRANSITION, $e->getReason());
        }

        // Publish v0 -> v1.
        $published = $publicationManager->publish($world['sa']->getId(), $pub->getId(), 0, QnaPublicPublicationStatus::Draft);
        self::assertSame(QnaPublicPublicationStatus::Published, $published->publication->getStatus());
        self::assertSame(1, $published->publication->getVersion());
        self::assertSame(1, $showcaseQuery->listPublished()->total);
        self::assertNotNull($showcaseQuery->findPublishedBySlug($initialSlug));

        // Update title AFTER publishing: slug remains identical, version increments (v1 -> v2).
        $updated = $publicationManager->updateEditorial(
            $world['sa']->getId(),
            $pub->getId(),
            'Guncel Vitrin Basligi',
            $pubQ.' Güncel ek.',
            $pubA,
            1,
            QnaPublicPublicationStatus::Published,
        );
        self::assertSame($initialSlug, $updated->publication->getSlug());
        self::assertSame(2, $updated->publication->getVersion());
        self::assertSame('Guncel Vitrin Basligi', $showcaseQuery->findPublishedBySlug($initialSlug)?->publicTitle);

        // Stale form (version 0, Draft) cannot overwrite newer published decision.
        try {
            $publicationManager->updateEditorial(
                $world['sa']->getId(),
                $pub->getId(),
                'Eski Sekme Ezme Basligi',
                $pubQ,
                $pubA,
                0,
                QnaPublicPublicationStatus::Draft,
            );
            self::fail('Stale edit must conflict.');
        } catch (QnaException $e) {
            self::assertSame(QnaException::REASON_PUBLICATION_CONFLICT, $e->getReason());
        }
        self::assertSame('Guncel Vitrin Basligi', $showcaseQuery->findPublishedBySlug($initialSlug)?->publicTitle);

        // Moderation hide MUST withdraw publication inside the same transaction; unhide MUST NOT auto-republish.
        $modReason = 'ModGerekceGizli87';
        $moderationManager->hide($world['sa']->getId(), $q->getId(), $modReason, 0, QnaQuestionVisibility::Visible);
        $this->em->clear();

        $repo = static::getContainer()->get(QnaPublicPublicationRepository::class);
        self::assertInstanceOf(QnaPublicPublicationRepository::class, $repo);
        $afterHidePub = $repo->findFreshById($pub->getId());
        self::assertInstanceOf(QnaPublicPublication::class, $afterHidePub);
        self::assertSame(QnaPublicPublicationStatus::Unpublished, $afterHidePub->getStatus());
        self::assertSame(0, $showcaseQuery->listPublished()->total);
        self::assertSame([], $showcaseQuery->listPublished()->subjectOptions);
        self::assertNull($showcaseQuery->findPublishedBySlug($initialSlug));

        // Publishing while source is hidden must fail.
        try {
            $publicationManager->publish($world['sa']->getId(), $pub->getId(), $afterHidePub->getVersion(), QnaPublicPublicationStatus::Unpublished);
            self::fail('Hidden source must block publishing.');
        } catch (QnaException $e) {
            self::assertSame(QnaException::REASON_SOURCE_NOT_ELIGIBLE, $e->getReason());
        }

        // Unhide source -> publication stays Unpublished until explicit publish.
        $moderationManager->unhide($world['sa']->getId(), $q->getId(), 'Geri acildi kontrol', 1, QnaQuestionVisibility::Hidden);
        $this->em->clear();
        $afterUnhidePub = $repo->findFreshById($pub->getId());
        self::assertInstanceOf(QnaPublicPublication::class, $afterUnhidePub);
        self::assertSame(QnaPublicPublicationStatus::Unpublished, $afterUnhidePub->getStatus());
        self::assertNull($showcaseQuery->findPublishedBySlug($initialSlug));

        // Explicit republish -> visible at the exact same slug URL!
        $republished = $publicationManager->publish(
            $world['sa']->getId(),
            $pub->getId(),
            $afterUnhidePub->getVersion(),
            QnaPublicPublicationStatus::Unpublished,
        );
        self::assertSame(QnaPublicPublicationStatus::Published, $republished->publication->getStatus());
        self::assertNotNull($showcaseQuery->findPublishedBySlug($initialSlug));

        // Explicit unpublish -> removed again.
        $unpublished = $publicationManager->unpublish(
            $world['sa']->getId(),
            $pub->getId(),
            $republished->publication->getVersion(),
            QnaPublicPublicationStatus::Published,
        );
        self::assertSame(QnaPublicPublicationStatus::Unpublished, $unpublished->publication->getStatus());
        self::assertNull($showcaseQuery->findPublishedBySlug($initialSlug));

        // Audit metadata contains only IDs/statuses/versions/reason_code and never private text, editorial text, reason, or email.
        $auditRows = $this->em->getConnection()->fetchFirstColumn(
            'SELECT metadata FROM security_audit_events WHERE action IN (:a1, :a2, :a3, :a4)',
            [
                'a1' => SecurityAuditAction::QnaPublicPublicationCreated->value,
                'a2' => SecurityAuditAction::QnaPublicPublicationUpdated->value,
                'a3' => SecurityAuditAction::QnaPublicPublicationPublished->value,
                'a4' => SecurityAuditAction::QnaPublicPublicationUnpublished->value,
            ],
        );
        self::assertCount(6, $auditRows);
        foreach ($auditRows as $json) {
            self::assertIsString($json);
            self::assertStringContainsString('qna_public_publication_id', $json);
            self::assertStringContainsString('qna_question_id', $json);
            self::assertStringNotContainsString($origQuestion, $json);
            self::assertStringNotContainsString($origAnswer, $json);
            self::assertStringNotContainsString($pubTitle, $json);
            self::assertStringNotContainsString('Guncel Vitrin Basligi', $json);
            self::assertStringNotContainsString($pubQ, $json);
            self::assertStringNotContainsString($pubA, $json);
            self::assertStringNotContainsString($modReason, $json);
            self::assertStringNotContainsString('@example.com', $json);
        }

        // Public visitor DTOs never expose source UUIDs, student/expert IDs, institution details, or moderation metadata.
        foreach ([PublicQnaShowcaseCard::class, PublicQnaShowcaseDetail::class, PublicQnaShowcasePage::class, PublicQnaSubjectFilterOption::class] as $dtoClass) {
            $ref = new \ReflectionClass($dtoClass);
            foreach ($ref->getProperties() as $prop) {
                self::assertDoesNotMatchRegularExpression(
                    '/questionId|student|expert|email|institution|moderation|reason|answeredBy|createdBy|updatedBy|^id$/i',
                    $prop->getName(),
                    $dtoClass.'::'.$prop->getName(),
                );
            }
        }
    }

    public function testConcurrentHideCommittedMidPublishTransactionAbortsPublish(): void
    {
        $world = $this->seedWorld('pub_race');
        $questionManager = static::getContainer()->get(QnaQuestionManager::class);
        $assignmentManager = static::getContainer()->get(QnaExpertAssignmentManager::class);
        $answerManager = static::getContainer()->get(QnaAnswerManager::class);
        $publicationManager = static::getContainer()->get(QnaPublicPublicationManager::class);
        self::assertInstanceOf(QnaQuestionManager::class, $questionManager);
        self::assertInstanceOf(QnaExpertAssignmentManager::class, $assignmentManager);
        self::assertInstanceOf(QnaAnswerManager::class, $answerManager);
        self::assertInstanceOf(QnaPublicPublicationManager::class, $publicationManager);

        $assignmentManager->assign($world['sa']->getId(), $world['expert']->getId(), $world['subject']->getId());
        $q = $questionManager->create($world['student'], $world['catalogSubject']->getSlug(), $world['catalogUnit']->getSlug(), $world['catalogTopic']->getSlug(), 'Yaris sorusu metni');
        $answerManager->recordAnswer($world['expert'], $q->getId(), 'Yaris uzman yaniti');
        $draft = $publicationManager->createDraft($world['sa']->getId(), $q->getId(), 'Yaris Vitrin Basligi', 'Editoryal yaris sorusu metni', 'Editoryal yaris yaniti metni');
        $this->em->clear();

        $conn1 = $this->em->getConnection();
        $conn1->beginTransaction();
        self::assertSame(
            QnaQuestionVisibility::Visible->value,
            $conn1->fetchOne('SELECT visibility FROM qna_questions WHERE id = :id', ['id' => $q->getId()->toBinary()]),
        );

        $conn2 = DriverManager::getConnection($conn1->getParams());
        try {
            $conn2->beginTransaction();
            $conn2->executeStatement(
                'UPDATE qna_questions SET visibility = :vis, moderation_reason = :r, moderated_by_id = :mb, moderated_at = UTC_TIMESTAMP(), moderation_version = 1, updated_at = UTC_TIMESTAMP() WHERE id = :id',
                [
                    'vis' => QnaQuestionVisibility::Hidden->value,
                    'r' => 'Es zamanli moderasyon gizlemesi',
                    'mb' => $world['sa']->getId()->toBinary(),
                    'id' => $q->getId()->toBinary(),
                ],
            );
            $conn2->commit();
        } finally {
            $conn2->close();
        }

        try {
            $publicationManager->publish($world['sa']->getId(), $draft->publication->getId(), 0, QnaPublicPublicationStatus::Draft);
            self::fail('Publish must abort when concurrent moderation hide commits.');
        } catch (QnaException $e) {
            self::assertSame(QnaException::REASON_SOURCE_NOT_ELIGIBLE, $e->getReason());
        } finally {
            if ($conn1->isTransactionActive()) {
                $conn1->rollBack();
            }
        }

        self::assertSame(
            QnaPublicPublicationStatus::Draft->value,
            $conn1->fetchOne('SELECT status FROM qna_public_publications WHERE id = :id', ['id' => $draft->publication->getId()->toBinary()]),
        );
    }

    /**
     * @return array{
     *     sa: User,
     *     admin: User,
     *     moderator: User,
     *     teacher: User,
     *     expert: User,
     *     student: User,
     *     subject: Subject,
     *     catalogSubject: CatalogSubject,
     *     catalogUnit: CatalogUnit,
     *     catalogTopic: CatalogTopic
     * }
     */
    private function seedWorld(string $prefix): array
    {
        $sa = $this->createUser($prefix.'-sa@example.com', UserRole::SuperAdmin);
        $admin = $this->createUser($prefix.'-admin@example.com', UserRole::Admin);
        $moderator = $this->createUser($prefix.'-mod@example.com', UserRole::Moderator);
        $teacher = $this->createUser($prefix.'-teacher@example.com', UserRole::Teacher);
        $expert = $this->createUser($prefix.'-expert@example.com', UserRole::ExpertTeacher);
        $student = $this->createUser($prefix.'-student@example.com', UserRole::Student);

        $profiles = static::getContainer()->get(StudentProfileManager::class);
        self::assertInstanceOf(StudentProfileManager::class, $profiles);
        $dto = new StudentProfileRequest();
        $dto->gradeLevel = GradeLevel::Grade1;
        $profiles->completeOnboarding($student, $dto);

        $subjects = static::getContainer()->get(SubjectManager::class);
        self::assertInstanceOf(SubjectManager::class, $subjects);
        $subject = $subjects->create($sa, $prefix.'_math', 'Matematik', 'seed');
        $outcome = $this->seedOutcome($sa, $subject, $prefix.'_m');

        $catalog = static::getContainer()->get(CatalogWriteService::class);
        self::assertInstanceOf(CatalogWriteService::class, $catalog);

        $catalogSubject = $catalog->createSubject(GradeLevel::Grade1, 'Matematik', null, 1, $prefix.'-mat');
        $catalog->assignCanonicalSubject($sa, $catalogSubject->getId(), $subject->getId(), 'seed');
        $catalog->publishSubject($catalogSubject->getId());
        $catalogUnit = $catalog->createUnit($catalogSubject->getId(), 'Sayılar', null, 0, $prefix.'-say');
        $catalog->publishUnit($catalogUnit->getId());
        $catalogTopic = $catalog->createTopic($catalogUnit->getId(), 'Toplama', null, 0, 15, $prefix.'-top');
        $catalog->publishTopic($catalogTopic->getId());

        $this->publishFreeLesson($teacher, $admin, $subject, $outcome, $catalogTopic, $prefix.'_lc');

        return [
            'sa' => $sa,
            'admin' => $admin,
            'moderator' => $moderator,
            'teacher' => $teacher,
            'expert' => $expert,
            'student' => $student,
            'subject' => $subject,
            'catalogSubject' => $catalogSubject,
            'catalogUnit' => $catalogUnit,
            'catalogTopic' => $catalogTopic,
        ];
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

    private function createUser(string $email, UserRole $role, bool $verified = true): User
    {
        $factory = static::getContainer()->get(UserFactory::class);
        self::assertInstanceOf(UserFactory::class, $factory);
        $initial = $role->isPrivilegedBootstrapRole() ? UserRole::Teacher : $role;
        $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', 'Test', 'Kullanici', $initial);
        if ($verified) {
            $user->markEmailVerified(new \DateTimeImmutable('2026-01-01 00:00:00'));
            $user->transitionTo(UserStatus::Active);
        }
        if ($initial !== $role) {
            $user->addGlobalRole($role);
        }
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        $users->save($user);

        return $user;
    }

    private function cleanup(): void
    {
        $conn = $this->em->getConnection();
        if ($conn->isTransactionActive()) {
            $conn->rollBack();
        }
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
    }
}
