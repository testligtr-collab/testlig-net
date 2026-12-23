<?php

declare(strict_types=1);

namespace App\Tests\Service\Qna;

use App\Dto\AdminQnaModerationDetail;
use App\Dto\AdminQnaModerationRow;
use App\Dto\AdminQnaOverviewRow;
use App\Dto\StudentProfileRequest;
use App\Entity\CatalogSubject;
use App\Entity\CatalogTopic;
use App\Entity\CatalogUnit;
use App\Entity\CurriculumLearningOutcome;
use App\Entity\QnaQuestion;
use App\Entity\Subject;
use App\Entity\User;
use App\Enum\GradeLevel;
use App\Enum\LearningContentScope;
use App\Enum\LearningContentType;
use App\Enum\QnaQuestionStatus;
use App\Enum\QnaQuestionVisibility;
use App\Enum\ResourceAccessClass;
use App\Enum\SecurityAuditAction;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Exception\QnaException;
use App\LearningContent\Content\LearningContentDocument;
use App\Repository\UserRepository;
use App\Service\AccessPackageManager;
use App\Service\Admin\AdminQnaModerationQuery;
use App\Service\Admin\AdminQnaOverviewQuery;
use App\Service\CatalogTopicLessonManager;
use App\Service\CatalogWriteService;
use App\Service\CurriculumLearningOutcomeManager;
use App\Service\CurriculumProgramManager;
use App\Service\CurriculumTopicManager;
use App\Service\CurriculumUnitManager;
use App\Service\LearningContentManager;
use App\Service\Qna\DoctrineQnaExpertScopeResolver;
use App\Service\Qna\QnaAnswerManager;
use App\Service\Qna\QnaExpertAssignmentManager;
use App\Service\Qna\QnaExpertQuery;
use App\Service\Qna\QnaModerationManager;
use App\Service\Qna\QnaQuestionManager;
use App\Service\Qna\QnaStudentQuery;
use App\Service\Qna\QnaText;
use App\Service\StudentProfileManager;
use App\Service\SubjectManager;
use App\Service\UserFactory;
use App\Tests\Support\AccessEntitlementDbCleanup;
use App\Tests\Support\LearningContentDbCleanup;
use App\Tests\Support\QnaDbCleanup;
use App\Tests\Support\QuestionBankDbCleanup;
use App\Tests\Support\SchoolListFixtures;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\UuidV7;

final class QnaModerationManagerTest extends KernelTestCase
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

    public function testModerationReasonValidationAndAuthorizationGates(): void
    {
        $world = $this->seedWorld('mod_auth');
        $questionManager = static::getContainer()->get(QnaQuestionManager::class);
        $moderationManager = static::getContainer()->get(QnaModerationManager::class);
        self::assertInstanceOf(QnaQuestionManager::class, $questionManager);
        self::assertInstanceOf(QnaModerationManager::class, $moderationManager);

        $question = $questionManager->create(
            $world['student'],
            $world['catalogSubject']->getSlug(),
            $world['catalogUnit']->getSlug(),
            $world['catalogTopic']->getSlug(),
            'Moderasyon yetki testi sorusu.',
        );

        foreach (['', '   ', "\n\t", 'kisa', "gecer\x07siz", str_repeat('a', 501)] as $badReason) {
            try {
                QnaText::moderationReason($badReason);
                self::fail('Expected invalid moderation reason rejection.');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        // Non-SuperAdmin roles (Admin, Moderator, ExpertTeacher, Teacher, Student) and unverified SA are denied.
        $unverifiedSa = $this->createUser('mod-unver-sa@example.com', UserRole::SuperAdmin, verified: false);
        foreach ([
            $world['admin'],
            $world['moderator'],
            $world['expert'],
            $world['teacher'],
            $world['student'],
            $unverifiedSa,
        ] as $deniedActor) {
            try {
                $moderationManager->hide($deniedActor->getId(), $question->getId(), 'Yetkisiz gizleme denemesi');
                self::fail('Non-SuperAdmin must not hide questions.');
            } catch (QnaException $exception) {
                self::assertSame(QnaException::REASON_UNAUTHORIZED, $exception->getReason());
            }
        }

        // Invalid reason -> invalid_moderation_reason and visibility stays Visible.
        try {
            $moderationManager->hide($world['sa']->getId(), $question->getId(), 'abc');
            self::fail('Short reason must be rejected.');
        } catch (QnaException $exception) {
            self::assertSame(QnaException::REASON_INVALID_MODERATION_REASON, $exception->getReason());
        }

        $reloaded = $this->em->find(QnaQuestion::class, $question->getId());
        self::assertInstanceOf(QnaQuestion::class, $reloaded);
        self::assertSame(QnaQuestionVisibility::Visible, $reloaded->getVisibility());
        self::assertSame(0, $reloaded->getModerationVersion());
    }

    public function testHideAndUnhidePendingAndAnsweredPreserveStatusAnswersAssignmentsAndRedactions(): void
    {
        $world = $this->seedWorld('mod_flow');
        $questionManager = static::getContainer()->get(QnaQuestionManager::class);
        $assignmentManager = static::getContainer()->get(QnaExpertAssignmentManager::class);
        $answerManager = static::getContainer()->get(QnaAnswerManager::class);
        $moderationManager = static::getContainer()->get(QnaModerationManager::class);
        $expertQuery = static::getContainer()->get(QnaExpertQuery::class);
        $studentQuery = static::getContainer()->get(QnaStudentQuery::class);
        $resolver = static::getContainer()->get(DoctrineQnaExpertScopeResolver::class);
        $overviewQuery = static::getContainer()->get(AdminQnaOverviewQuery::class);
        $moderationQuery = static::getContainer()->get(AdminQnaModerationQuery::class);

        self::assertInstanceOf(QnaQuestionManager::class, $questionManager);
        self::assertInstanceOf(QnaExpertAssignmentManager::class, $assignmentManager);
        self::assertInstanceOf(QnaAnswerManager::class, $answerManager);
        self::assertInstanceOf(QnaModerationManager::class, $moderationManager);
        self::assertInstanceOf(QnaExpertQuery::class, $expertQuery);
        self::assertInstanceOf(QnaStudentQuery::class, $studentQuery);
        self::assertInstanceOf(DoctrineQnaExpertScopeResolver::class, $resolver);
        self::assertInstanceOf(AdminQnaOverviewQuery::class, $overviewQuery);
        self::assertInstanceOf(AdminQnaModerationQuery::class, $moderationQuery);

        $revokedExpert = $this->createUser('mod-revoked-exp@example.com', UserRole::ExpertTeacher);
        $activeAssignment = $assignmentManager->assign($world['sa']->getId(), $world['expert']->getId(), $world['subject']->getId());
        $revokedAssignment = $assignmentManager->assign($world['sa']->getId(), $revokedExpert->getId(), $world['subject']->getId());
        self::assertTrue($activeAssignment->created);
        self::assertTrue($assignmentManager->revoke($world['sa']->getId(), $revokedAssignment->assignment->getId()));

        $secretQuestionBody = 'Gizlenecek bekleyen soru metni OzelKelime99';
        $pendingQ = $questionManager->create(
            $world['student'],
            $world['catalogSubject']->getSlug(),
            $world['catalogUnit']->getSlug(),
            $world['catalogTopic']->getSlug(),
            $secretQuestionBody,
        );

        $secretAnswerBody = 'Gizlenecek mevcut uzman yaniti YanitGizli88';
        $answeredQ = $questionManager->create(
            $world['student'],
            $world['catalogSubject']->getSlug(),
            $world['catalogUnit']->getSlug(),
            $world['catalogTopic']->getSlug(),
            'Onceden yanitlanmis soru metni SorunGizli77',
        );
        $answerManager->recordAnswer($world['expert'], $answeredQ->getId(), $secretAnswerBody);

        // Chain A: Hide pending question.
        $hideReason = 'Yonetici gizli gerekcesi IhlalKod42';
        $hideResult = $moderationManager->hide($world['sa']->getId(), $pendingQ->getId(), $hideReason, 0, QnaQuestionVisibility::Visible);
        self::assertTrue($hideResult->changed);
        self::assertSame(QnaQuestionVisibility::Hidden, $hideResult->question->getVisibility());
        self::assertSame(QnaQuestionStatus::Pending, $hideResult->question->getStatus());
        self::assertSame(1, $hideResult->question->getModerationVersion());

        // Expert queue, direct resolver & recordAnswer reject hidden question; assignment remains active.
        self::assertFalse($resolver->canAccessQuestion($world['expert'], $hideResult->question));
        $expertList = $expertQuery->listForExpert($world['expert'], 'pending');
        self::assertSame(0, $expertList['pending_count']);
        self::assertCount(0, $expertList['rows']);
        self::assertNull($expertQuery->detailForExpert($world['expert'], $pendingQ->getId()));
        try {
            $answerManager->recordAnswer($world['expert'], $pendingQ->getId(), 'Gizli soruya yanit denemesi');
            self::fail('Hidden question must reject expert answer.');
        } catch (QnaException $exception) {
            self::assertSame(QnaException::REASON_QUESTION_HIDDEN, $exception->getReason());
        }
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM qna_expert_subject_assignments WHERE status = 'active'"));

        // Student owner sees moderation notice without hidden body or admin reason; other student still gets null.
        $studentList = $studentQuery->listForStudent($world['student']);
        self::assertCount(2, $studentList);
        $hiddenSummary = null;
        foreach ($studentList as $item) {
            if ($item->id === $pendingQ->getId()->toRfc4122()) {
                $hiddenSummary = $item;
            }
        }
        self::assertNotNull($hiddenSummary);
        self::assertTrue($hiddenSummary->moderated);
        self::assertSame('Moderasyona alındı', $hiddenSummary->statusLabel);
        self::assertStringNotContainsString('OzelKelime99', $hiddenSummary->excerpt);
        self::assertStringNotContainsString('IhlalKod42', $hiddenSummary->excerpt);

        $studentDetail = $studentQuery->detailForStudent($world['student'], $pendingQ->getId());
        self::assertNotNull($studentDetail);
        self::assertTrue($studentDetail->moderated);
        self::assertNull($studentDetail->questionText);
        self::assertNull($studentDetail->answerText);
        self::assertStringNotContainsString('IhlalKod42', (string) $studentDetail->moderationNotice);
        self::assertNull($studentQuery->detailForStudent($world['otherStudent'], $pendingQ->getId()));

        // Chain B: Hide answered question -> status & answer preserved in DB, hidden from student & expert.
        $hideAnsReason = 'Yanitli soru moderasyon gerekcesi GizliGerekce55';
        $hideAnsResult = $moderationManager->hide($world['sa']->getId(), $answeredQ->getId(), $hideAnsReason, 0, QnaQuestionVisibility::Visible);
        self::assertTrue($hideAnsResult->changed);
        self::assertSame(QnaQuestionStatus::Answered, $hideAnsResult->question->getStatus());
        self::assertNotNull($hideAnsResult->question->getAnsweredAt());
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM qna_answers'));

        $answeredExpertList = $expertQuery->listForExpert($world['expert'], 'answered');
        self::assertSame(0, $answeredExpertList['answered_count']);
        self::assertNull($expertQuery->detailForExpert($world['expert'], $answeredQ->getId()));

        $hiddenAnsweredStudent = $studentQuery->detailForStudent($world['student'], $answeredQ->getId());
        self::assertNotNull($hiddenAnsweredStudent);
        self::assertTrue($hiddenAnsweredStudent->moderated);
        self::assertFalse($hiddenAnsweredStudent->answered);
        self::assertNull($hiddenAnsweredStudent->questionText);
        self::assertNull($hiddenAnsweredStudent->answerText);
        self::assertStringNotContainsString('GizliGerekce55', (string) $hiddenAnsweredStudent->moderationNotice);

        // Overview privacy boundary stays intact even with hidden questions.
        $overview = $overviewQuery->overview();
        self::assertSame(2, $overview->total);
        $overviewSerialized = json_encode($overview, \JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('OzelKelime99', $overviewSerialized);
        self::assertStringNotContainsString('SorunGizli77', $overviewSerialized);
        self::assertStringNotContainsString('YanitGizli88', $overviewSerialized);
        self::assertStringNotContainsString('IhlalKod42', $overviewSerialized);
        self::assertStringNotContainsString('student@example.com', $overviewSerialized);

        // Idempotent repeated hide with current/no version does not emit duplicate success audit or mutate version.
        $repeatHide = $moderationManager->hide($world['sa']->getId(), $pendingQ->getId(), 'Tekrar gizleme');
        self::assertFalse($repeatHide->changed);
        self::assertSame(1, $repeatHide->question->getModerationVersion());
        self::assertSame(2, (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM security_audit_events WHERE action = :a',
            ['a' => SecurityAuditAction::QnaQuestionHidden->value],
        ));

        // Stale form / version conflict cannot silently overwrite newer moderation decision.
        try {
            $moderationManager->hide($world['sa']->getId(), $pendingQ->getId(), 'Eski sekme ezme', 0, QnaQuestionVisibility::Visible);
            self::fail('Stale version must trigger conflict.');
        } catch (QnaException $exception) {
            self::assertSame(QnaException::REASON_CONFLICT, $exception->getReason());
        }

        // Unhide both questions -> pending returns ONLY to active assigned expert (not revoked), answered restores exact answer & blocks 2nd answer.
        $unhidePending = $moderationManager->unhide($world['sa']->getId(), $pendingQ->getId(), 'Inceleme tamamlandi geri acildi', 1, QnaQuestionVisibility::Hidden);
        self::assertTrue($unhidePending->changed);
        self::assertSame(QnaQuestionVisibility::Visible, $unhidePending->question->getVisibility());
        self::assertSame(QnaQuestionStatus::Pending, $unhidePending->question->getStatus());
        self::assertSame(2, $unhidePending->question->getModerationVersion());

        self::assertTrue($resolver->canAccessQuestion($world['expert'], $unhidePending->question));
        self::assertFalse($resolver->canAccessQuestion($revokedExpert, $unhidePending->question));
        self::assertCount(1, $expertQuery->listForExpert($world['expert'], 'pending')['rows']);
        self::assertCount(0, $expertQuery->listForExpert($revokedExpert, 'pending')['rows']);

        // Stale v0 hide form submitted AFTER hide(v1)->unhide(v2) must fail conflict instead of re-hiding!
        try {
            $moderationManager->hide($world['sa']->getId(), $pendingQ->getId(), 'Eski form geri acma sonrasini ezmemeli', 0, QnaQuestionVisibility::Visible);
            self::fail('Stale v0 form must not overwrite unhide v2.');
        } catch (QnaException $exception) {
            self::assertSame(QnaException::REASON_CONFLICT, $exception->getReason());
        }
        $afterStaleCheck = $this->em->find(QnaQuestion::class, $pendingQ->getId());
        self::assertInstanceOf(QnaQuestion::class, $afterStaleCheck);
        self::assertSame(QnaQuestionVisibility::Visible, $afterStaleCheck->getVisibility());

        $unhideAnswered = $moderationManager->unhide($world['sa']->getId(), $answeredQ->getId(), 'Yanitli soru geri acildi', 1, QnaQuestionVisibility::Hidden);
        self::assertTrue($unhideAnswered->changed);
        self::assertSame(QnaQuestionStatus::Answered, $unhideAnswered->question->getStatus());

        $restoredAnsweredStudent = $studentQuery->detailForStudent($world['student'], $answeredQ->getId());
        self::assertNotNull($restoredAnsweredStudent);
        self::assertFalse($restoredAnsweredStudent->moderated);
        self::assertTrue($restoredAnsweredStudent->answered);
        self::assertSame('Yanıtlandı', $restoredAnsweredStudent->statusLabel);
        self::assertSame($secretAnswerBody, $restoredAnsweredStudent->answerText);

        // No second answer can be created after unhide.
        try {
            $answerManager->recordAnswer($world['expert'], $answeredQ->getId(), 'Ikinci yanit denemesi');
            self::fail('Second answer must fail after unhide.');
        } catch (QnaException $exception) {
            self::assertSame(QnaException::REASON_ALREADY_ANSWERED, $exception->getReason());
        }
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM qna_answers'));

        // Repeated unhide is idempotent (no duplicate audit).
        $repeatUnhide = $moderationManager->unhide($world['sa']->getId(), $answeredQ->getId(), 'Tekrar geri acma');
        self::assertFalse($repeatUnhide->changed);
        self::assertSame(2, (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM security_audit_events WHERE action = :a',
            ['a' => SecurityAuditAction::QnaQuestionUnhidden->value],
        ));

        // Audit metadata never leaks moderation reason, question body, answer body, or emails.
        $auditRows = $this->em->getConnection()->fetchFirstColumn(
            'SELECT metadata FROM security_audit_events WHERE action IN (:a1, :a2)',
            [
                'a1' => SecurityAuditAction::QnaQuestionHidden->value,
                'a2' => SecurityAuditAction::QnaQuestionUnhidden->value,
            ],
        );
        self::assertCount(4, $auditRows);
        foreach ($auditRows as $json) {
            self::assertIsString($json);
            self::assertStringNotContainsString('IhlalKod42', $json);
            self::assertStringNotContainsString('GizliGerekce55', $json);
            self::assertStringNotContainsString('Inceleme tamamlandi', $json);
            self::assertStringNotContainsString('OzelKelime99', $json);
            self::assertStringNotContainsString('YanitGizli88', $json);
            self::assertStringNotContainsString('@example.com', $json);
            self::assertStringContainsString('qna_question_id', $json);
            self::assertStringContainsString('old_visibility', $json);
            self::assertStringContainsString('visibility', $json);
        }

        // Moderation DTOs expose zero student/expert PII properties.
        foreach ([AdminQnaModerationRow::class, AdminQnaModerationDetail::class, AdminQnaOverviewRow::class] as $dtoClass) {
            $ref = new \ReflectionClass($dtoClass);
            foreach ($ref->getProperties() as $prop) {
                self::assertDoesNotMatchRegularExpression('/student|email|expert|answeredBy/i', $prop->getName());
            }
        }
    }

    public function testConcurrentHideCommittedMidAnswerTransactionBlocksAnswerViaCurrentRead(): void
    {
        $world = $this->seedWorld('mod_conc_hide');
        $questionManager = static::getContainer()->get(QnaQuestionManager::class);
        $assignmentManager = static::getContainer()->get(QnaExpertAssignmentManager::class);
        $answerManager = static::getContainer()->get(QnaAnswerManager::class);
        self::assertInstanceOf(QnaQuestionManager::class, $questionManager);
        self::assertInstanceOf(QnaExpertAssignmentManager::class, $assignmentManager);
        self::assertInstanceOf(QnaAnswerManager::class, $answerManager);

        $question = $questionManager->create(
            $world['student'],
            $world['catalogSubject']->getSlug(),
            $world['catalogUnit']->getSlug(),
            $world['catalogTopic']->getSlug(),
            'Es zamanli gizleme yarisi sorusu',
        );
        $assignmentManager->assign($world['sa']->getId(), $world['expert']->getId(), $world['subject']->getId());
        $this->em->clear();

        // Connection 1 starts REPEATABLE READ transaction and snapshots 'visible'.
        $conn1 = $this->em->getConnection();
        $conn1->beginTransaction();
        self::assertSame(
            QnaQuestionVisibility::Visible->value,
            $conn1->fetchOne('SELECT visibility FROM qna_questions WHERE id = :id', ['id' => $question->getId()->toBinary()]),
        );

        // Independent connection 2 commits moderation hide.
        $conn2 = DriverManager::getConnection($conn1->getParams());
        try {
            $conn2->beginTransaction();
            $conn2->executeStatement(
                'UPDATE qna_questions SET visibility = :vis, moderation_reason = :r, moderated_by_id = :mb, moderated_at = UTC_TIMESTAMP(), moderation_version = 1, updated_at = UTC_TIMESTAMP() WHERE id = :id',
                [
                    'vis' => QnaQuestionVisibility::Hidden->value,
                    'r' => 'Es zamanli gizleme karari',
                    'mb' => $world['sa']->getId()->toBinary(),
                    'id' => $question->getId()->toBinary(),
                ],
            );
            $conn2->commit();
        } finally {
            $conn2->close();
        }

        // Plain snapshot read in conn1 still sees 'visible'.
        self::assertSame(
            QnaQuestionVisibility::Visible->value,
            $conn1->fetchOne('SELECT visibility FROM qna_questions WHERE id = :id', ['id' => $question->getId()->toBinary()]),
        );

        // QnaAnswerManager locks row with FOR UPDATE + HINT_REFRESH, observes 'hidden', and aborts without writing answer.
        try {
            $answerManager->recordAnswer($world['expert'], $question->getId(), 'Gizleme sonrasi yaris yaniti');
            self::fail('In-flight answer must abort when concurrent hide committed first.');
        } catch (QnaException $exception) {
            self::assertSame(QnaException::REASON_QUESTION_HIDDEN, $exception->getReason());
        } finally {
            if ($conn1->isTransactionActive()) {
                $conn1->rollBack();
            }
        }

        self::assertSame(0, (int) $conn1->fetchOne('SELECT COUNT(*) FROM qna_answers'));
        self::assertSame(
            QnaQuestionStatus::Pending->value,
            $conn1->fetchOne('SELECT status FROM qna_questions WHERE id = :id', ['id' => $question->getId()->toBinary()]),
        );
    }

    public function testConcurrentAnswerCommittedBeforeHidePreservesAnswerAndStatus(): void
    {
        $world = $this->seedWorld('mod_conc_ans');
        $questionManager = static::getContainer()->get(QnaQuestionManager::class);
        $assignmentManager = static::getContainer()->get(QnaExpertAssignmentManager::class);
        $moderationManager = static::getContainer()->get(QnaModerationManager::class);
        self::assertInstanceOf(QnaQuestionManager::class, $questionManager);
        self::assertInstanceOf(QnaExpertAssignmentManager::class, $assignmentManager);
        self::assertInstanceOf(QnaModerationManager::class, $moderationManager);

        $question = $questionManager->create(
            $world['student'],
            $world['catalogSubject']->getSlug(),
            $world['catalogUnit']->getSlug(),
            $world['catalogTopic']->getSlug(),
            'Once yanit sonra gizleme yaris sorusu',
        );
        $assignmentManager->assign($world['sa']->getId(), $world['expert']->getId(), $world['subject']->getId());
        $this->em->clear();

        // Connection 1 starts REPEATABLE READ transaction before answer commits (snapshots 'pending').
        $conn1 = $this->em->getConnection();
        $conn1->beginTransaction();
        self::assertSame(
            QnaQuestionStatus::Pending->value,
            $conn1->fetchOne('SELECT status FROM qna_questions WHERE id = :id', ['id' => $question->getId()->toBinary()]),
        );

        // Connection 2 records an answer and transitions status to 'answered'.
        $answerId = new UuidV7();
        $conn2 = DriverManager::getConnection($conn1->getParams());
        try {
            $conn2->beginTransaction();
            $conn2->executeStatement(
                'UPDATE qna_questions SET status = :st, answered_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = :id',
                ['st' => QnaQuestionStatus::Answered->value, 'id' => $question->getId()->toBinary()],
            );
            $conn2->executeStatement(
                'INSERT INTO qna_answers (id, question_id, answered_by_id, answer_text, created_at) VALUES (:aid, :qid, :uid, :txt, UTC_TIMESTAMP())',
                [
                    'aid' => $answerId->toBinary(),
                    'qid' => $question->getId()->toBinary(),
                    'uid' => $world['expert']->getId()->toBinary(),
                    'txt' => 'Once kaydedilen yarisma yaniti',
                ],
            );
            $conn2->commit();
        } finally {
            $conn2->close();
        }

        // QnaModerationManager::hide uses FOR UPDATE + HINT_REFRESH, hides without wiping status/answeredAt/qna_answers!
        try {
            $hideResult = $moderationManager->hide($world['sa']->getId(), $question->getId(), 'Yanit sonrasinda gizleme', 0, QnaQuestionVisibility::Visible);
            self::assertTrue($hideResult->changed);
            self::assertSame(QnaQuestionStatus::Answered, $hideResult->question->getStatus());
            self::assertSame(QnaQuestionVisibility::Hidden, $hideResult->question->getVisibility());
        } finally {
            if ($conn1->isTransactionActive()) {
                $conn1->commit();
            }
        }

        self::assertSame(1, (int) $conn1->fetchOne('SELECT COUNT(*) FROM qna_answers WHERE question_id = :qid', ['qid' => $question->getId()->toBinary()]));
        self::assertSame(
            QnaQuestionStatus::Answered->value,
            $conn1->fetchOne('SELECT status FROM qna_questions WHERE id = :id', ['id' => $question->getId()->toBinary()]),
        );
        self::assertSame(
            'Once kaydedilen yarisma yaniti',
            $conn1->fetchOne('SELECT answer_text FROM qna_answers WHERE question_id = :qid', ['qid' => $question->getId()->toBinary()]),
        );
    }

    public function testModerationQueryPaginationFilteringAndDeterministicOrdering(): void
    {
        $world = $this->seedWorld('mod_page');
        $questionManager = static::getContainer()->get(QnaQuestionManager::class);
        $moderationManager = static::getContainer()->get(QnaModerationManager::class);
        $moderationQuery = static::getContainer()->get(AdminQnaModerationQuery::class);
        self::assertInstanceOf(QnaQuestionManager::class, $questionManager);
        self::assertInstanceOf(QnaModerationManager::class, $moderationManager);
        self::assertInstanceOf(AdminQnaModerationQuery::class, $moderationQuery);

        // Create 26 Math questions + 1 Science question = 27 total (pageSize=25 -> page 1=25, page 2=2).
        $mathIds = [];
        for ($i = 1; $i <= 26; ++$i) {
            $q = $questionManager->create(
                $world['student'],
                $world['catalogSubject']->getSlug(),
                $world['catalogUnit']->getSlug(),
                $world['catalogTopic']->getSlug(),
                \sprintf('Sayfalama matematik sorusu #%02d', $i),
            );
            $mathIds[] = $q->getId();
        }
        $sciQ = $questionManager->create(
            $world['student'],
            $world['otherCatalogSubject']->getSlug(),
            $world['otherCatalogUnit']->getSlug(),
            $world['otherCatalogTopic']->getSlug(),
            'Fen bilimleri tek soru kaydi',
        );

        $moderationManager->hide($world['sa']->getId(), $mathIds[0], 'Birinci soru gizli kalacak');
        $moderationManager->hide($world['sa']->getId(), $sciQ->getId(), 'Fen sorusu gizli kalacak');

        $page1 = $moderationQuery->listPage(1, null, null);
        self::assertSame(27, $page1->totalAll);
        self::assertSame(25, $page1->visibleCount);
        self::assertSame(2, $page1->hiddenCount);
        self::assertSame(27, $page1->filteredTotal);
        self::assertSame(1, $page1->page);
        self::assertSame(2, $page1->lastPage);
        self::assertCount(25, $page1->rows);

        // Deterministic descending order (newest UUIDv7 / createdAt first).
        self::assertSame($sciQ->getId()->toRfc4122(), $page1->rows[0]->id);
        self::assertSame($mathIds[25]->toRfc4122(), $page1->rows[1]->id);

        $page2 = $moderationQuery->listPage(2, null, null);
        self::assertSame(2, $page2->page);
        self::assertCount(2, $page2->rows);

        // Filter by hidden visibility.
        $hiddenOnly = $moderationQuery->listPage(1, QnaQuestionVisibility::Hidden, null);
        self::assertSame(2, $hiddenOnly->filteredTotal);
        self::assertCount(2, $hiddenOnly->rows);

        // Filter by Science subject + Visible -> 0 rows, Science + Hidden -> 1 row.
        $sciVisible = $moderationQuery->listPage(1, QnaQuestionVisibility::Visible, $world['otherSubject']->getId());
        self::assertSame(1, $sciVisible->totalAll);
        self::assertSame(0, $sciVisible->visibleCount);
        self::assertSame(1, $sciVisible->hiddenCount);
        self::assertCount(0, $sciVisible->rows);

        $sciHidden = $moderationQuery->listPage(1, QnaQuestionVisibility::Hidden, $world['otherSubject']->getId());
        self::assertCount(1, $sciHidden->rows);
        self::assertSame($sciQ->getId()->toRfc4122(), $sciHidden->rows[0]->id);
    }

    /**
     * @return array{
     *     sa: User,
     *     admin: User,
     *     moderator: User,
     *     teacher: User,
     *     expert: User,
     *     student: User,
     *     otherStudent: User,
     *     subject: Subject,
     *     otherSubject: Subject,
     *     catalogSubject: CatalogSubject,
     *     catalogUnit: CatalogUnit,
     *     catalogTopic: CatalogTopic,
     *     otherCatalogSubject: CatalogSubject,
     *     otherCatalogUnit: CatalogUnit,
     *     otherCatalogTopic: CatalogTopic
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
        $otherStudent = $this->createUser($prefix.'-other@example.com', UserRole::Student);

        $profiles = static::getContainer()->get(StudentProfileManager::class);
        self::assertInstanceOf(StudentProfileManager::class, $profiles);
        foreach ([$student, $otherStudent] as $st) {
            $dto = new StudentProfileRequest();
            $dto->gradeLevel = GradeLevel::Grade1;
            $profiles->completeOnboarding($st, $dto);
            SchoolListFixtures::assignStudentSchool($this->em, $st);
        }

        $subjects = static::getContainer()->get(SubjectManager::class);
        self::assertInstanceOf(SubjectManager::class, $subjects);
        $subject = $subjects->create($sa, $prefix.'_math', 'Matematik', 'seed');
        $otherSubject = $subjects->create($sa, $prefix.'_fen', 'Fen Bilimleri', 'seed');

        $mathOutcome = $this->seedOutcome($sa, $subject, $prefix.'_m');
        $fenOutcome = $this->seedOutcome($sa, $otherSubject, $prefix.'_f');

        $catalog = static::getContainer()->get(CatalogWriteService::class);
        self::assertInstanceOf(CatalogWriteService::class, $catalog);

        $catalogSubject = $catalog->createSubject(GradeLevel::Grade1, 'Matematik', null, 1, $prefix.'-mat');
        $catalog->assignCanonicalSubject($sa, $catalogSubject->getId(), $subject->getId(), 'seed');
        $catalog->publishSubject($catalogSubject->getId());
        $catalogUnit = $catalog->createUnit($catalogSubject->getId(), 'Sayılar', null, 0, $prefix.'-say');
        $catalog->publishUnit($catalogUnit->getId());
        $catalogTopic = $catalog->createTopic($catalogUnit->getId(), 'Toplama', null, 0, 15, $prefix.'-top');
        $catalog->publishTopic($catalogTopic->getId());

        $otherCatalogSubject = $catalog->createSubject(GradeLevel::Grade1, 'Fen Bilimleri', null, 2, $prefix.'-fen');
        $catalog->assignCanonicalSubject($sa, $otherCatalogSubject->getId(), $otherSubject->getId(), 'seed');
        $catalog->publishSubject($otherCatalogSubject->getId());
        $otherCatalogUnit = $catalog->createUnit($otherCatalogSubject->getId(), 'Madde', null, 0, $prefix.'-mad');
        $catalog->publishUnit($otherCatalogUnit->getId());
        $otherCatalogTopic = $catalog->createTopic($otherCatalogUnit->getId(), 'Haller', null, 0, 15, $prefix.'-hal');
        $catalog->publishTopic($otherCatalogTopic->getId());

        $this->publishFreeLesson($teacher, $admin, $subject, $mathOutcome, $catalogTopic, $prefix.'_lc1');
        $this->publishFreeLesson($teacher, $admin, $otherSubject, $fenOutcome, $otherCatalogTopic, $prefix.'_lc2');

        return [
            'sa' => $sa,
            'admin' => $admin,
            'moderator' => $moderator,
            'teacher' => $teacher,
            'expert' => $expert,
            'student' => $student,
            'otherStudent' => $otherStudent,
            'subject' => $subject,
            'otherSubject' => $otherSubject,
            'catalogSubject' => $catalogSubject,
            'catalogUnit' => $catalogUnit,
            'catalogTopic' => $catalogTopic,
            'otherCatalogSubject' => $otherCatalogSubject,
            'otherCatalogUnit' => $otherCatalogUnit,
            'otherCatalogTopic' => $otherCatalogTopic,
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
        if ($sm->tablesExist(['users'])) {
            $conn->executeStatement('DELETE FROM users');
        }
    }
}
