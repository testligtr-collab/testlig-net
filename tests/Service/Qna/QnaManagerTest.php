<?php

declare(strict_types=1);

namespace App\Tests\Service\Qna;

use App\Dto\AdminQnaOverviewRow;
use App\Dto\QnaExpertScopeDecision;
use App\Dto\StudentProfileRequest;
use App\Dto\TeacherProfessionalProfileRequest;
use App\Entity\CatalogSubject;
use App\Entity\CatalogTopic;
use App\Entity\CatalogUnit;
use App\Entity\CurriculumLearningOutcome;
use App\Entity\QnaQuestion;
use App\Entity\Subject;
use App\Entity\User;
use App\Enum\GradeLevel;
use App\Enum\InstitutionMembershipRole;
use App\Enum\InstitutionType;
use App\Enum\LearningContentScope;
use App\Enum\LearningContentType;
use App\Enum\QnaQuestionScope;
use App\Enum\QnaQuestionStatus;
use App\Enum\ResourceAccessClass;
use App\Enum\SecurityAuditAction;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Exception\QnaException;
use App\LearningContent\Content\LearningContentDocument;
use App\Repository\QnaAnswerRepository;
use App\Repository\UserRepository;
use App\Service\AccessPackageManager;
use App\Service\ActiveVerifiedUserPolicy;
use App\Service\CatalogTopicLessonManager;
use App\Service\CatalogWriteService;
use App\Service\CurriculumLearningOutcomeManager;
use App\Service\CurriculumProgramManager;
use App\Service\CurriculumTopicManager;
use App\Service\CurriculumUnitManager;
use App\Service\FreshUserLoader;
use App\Service\InstitutionCreator;
use App\Service\InstitutionMembershipManager;
use App\Service\InstitutionStatusManager;
use App\Service\LearningContentManager;
use App\Service\Qna\DoctrineQnaExpertScopeResolver;
use App\Service\Qna\QnaAnswerManager;
use App\Service\Qna\QnaExpertQuery;
use App\Service\Qna\QnaExpertScopeResolverInterface;
use App\Service\Qna\QnaQuestionManager;
use App\Service\Qna\QnaStudentQuery;
use App\Service\Qna\QnaText;
use App\Service\SecurityAuditRecorder;
use App\Service\StudentProfileManager;
use App\Service\SubjectManager;
use App\Service\TeacherProfessionalProfileManager;
use App\Service\UserFactory;
use App\Tests\Support\AccessEntitlementDbCleanup;
use App\Tests\Support\LearningContentDbCleanup;
use App\Tests\Support\QnaDbCleanup;
use App\Tests\Support\QuestionBankDbCleanup;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

final class QnaManagerTest extends KernelTestCase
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

    public function testTextValidationRejectsInvalidAndPreservesPlainText(): void
    {
        self::assertSame('2 < 5 ve <script>alert(1)</script>', QnaText::question("  2 < 5 ve <script>alert(1)</script>\r\n "));
        self::assertSame("Satır 1\nSatır 2", QnaText::answer("Satır 1\r\nSatır 2"));

        foreach (['', '   ', "\t\n", 'ab', "geçer\x07siz", str_repeat('a', 2001)] as $bad) {
            try {
                QnaText::question($bad);
                self::fail('Expected invalid question rejection.');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testStudentQuestionCreationTopicIsolationAndAuditRedaction(): void
    {
        $world = $this->seedPlatformAndInstitutionWorld('qna_mgr');
        $manager = static::getContainer()->get(QnaQuestionManager::class);
        self::assertInstanceOf(QnaQuestionManager::class, $manager);

        $secretText = 'Soru icerigi <script>alert(1)</script> '.str_repeat('uzunkelime', 10);
        $created = $manager->create(
            $world['student'],
            $world['platformSubject']->getSlug(),
            $world['platformUnit']->getSlug(),
            $world['platformTopic']->getSlug(),
            $secretText,
        );

        self::assertSame(QnaQuestionStatus::Pending, $created->getStatus());
        self::assertSame(QnaQuestionScope::Platform, $created->getScope());
        self::assertSame($world['subject']->getId()->toRfc4122(), $created->getCanonicalSubject()->getId()->toRfc4122());
        self::assertSame(GradeLevel::Grade1, $created->getGradeLevel());

        $auditPayload = $this->em->getConnection()->fetchOne(
            'SELECT metadata FROM security_audit_events WHERE action = :action ORDER BY occurred_at DESC LIMIT 1',
            ['action' => SecurityAuditAction::QnaQuestionCreated->value],
        );
        self::assertIsString($auditPayload);
        self::assertStringNotContainsString('alert(1)', $auditPayload);
        self::assertStringNotContainsString('uzunkelime', $auditPayload);
        self::assertStringNotContainsString('student@example.com', $auditPayload);

        // Institution-only topic must stay excluded from V1 platform Q&A even for an enrolled member.
        try {
            $manager->create(
                $world['student'],
                $world['instCatalogSubject']->getSlug(),
                $world['instUnit']->getSlug(),
                $world['instTopic']->getSlug(),
                'Kurum icerigi icin soru',
            );
            self::fail('Institution-only topic must be rejected.');
        } catch (QnaException $exception) {
            self::assertSame(QnaException::REASON_TOPIC_NOT_ACCESSIBLE, $exception->getReason());
        }

        // Entitlement-required topic without license must be rejected.
        try {
            $manager->create(
                $world['student'],
                $world['platformSubject']->getSlug(),
                $world['platformUnit']->getSlug(),
                $world['lockedTopic']->getSlug(),
                'Lisanssiz ucretli konu sorusu',
            );
            self::fail('Unlicensed entitlement-required topic must be rejected.');
        } catch (QnaException $exception) {
            self::assertSame(QnaException::REASON_TOPIC_NOT_ACCESSIBLE, $exception->getReason());
        }

        // Draft topic must be rejected.
        try {
            $manager->create(
                $world['student'],
                $world['platformSubject']->getSlug(),
                $world['platformUnit']->getSlug(),
                $world['draftTopic']->getSlug(),
                'Taslak konu sorusu',
            );
            self::fail('Draft topic must be rejected.');
        } catch (QnaException $exception) {
            self::assertSame(QnaException::REASON_TOPIC_NOT_ACCESSIBLE, $exception->getReason());
        }

        // Unverified student must be rejected.
        $unverified = $this->createUser('qna-unverified@example.com', UserRole::Student, verified: false);
        try {
            $manager->create(
                $unverified,
                $world['platformSubject']->getSlug(),
                $world['platformUnit']->getSlug(),
                $world['platformTopic']->getSlug(),
                'Dogrulanmamis hesap sorusu',
            );
            self::fail('Unverified student must be rejected.');
        } catch (QnaException $exception) {
            self::assertSame(QnaException::REASON_UNAUTHORIZED, $exception->getReason());
        }
    }

    public function testDoctrineExpertScopeResolverFailsClosedEvenWithSelfEditedProfile(): void
    {
        $world = $this->seedPlatformAndInstitutionWorld('qna_scope');
        $questionManager = static::getContainer()->get(QnaQuestionManager::class);
        self::assertInstanceOf(QnaQuestionManager::class, $questionManager);
        $question = $questionManager->create(
            $world['student'],
            $world['platformSubject']->getSlug(),
            $world['platformUnit']->getSlug(),
            $world['platformTopic']->getSlug(),
            'Toplama islemi nasil yapilir?',
        );

        // Expert edits self-service professional profile to claim the exact subject.
        $expert = $this->createUser('qna-expert-prof@example.com', UserRole::ExpertTeacher);
        $profileManager = static::getContainer()->get(TeacherProfessionalProfileManager::class);
        self::assertInstanceOf(TeacherProfessionalProfileManager::class, $profileManager);
        $req = new TeacherProfessionalProfileRequest();
        $req->subject = $world['subject'];
        $req->gradeLevels = [GradeLevel::Grade1];
        $profileManager->save($expert, $req);

        $resolver = static::getContainer()->get(DoctrineQnaExpertScopeResolver::class);
        self::assertInstanceOf(DoctrineQnaExpertScopeResolver::class, $resolver);

        foreach ([$expert, $world['teacher'], $world['admin'], $world['sa']] as $actor) {
            $decision = $resolver->resolve($actor);
            self::assertFalse($decision->hasAuthorizedSubjects());
            self::assertFalse($resolver->canAccessQuestion($actor, $question));
        }

        $answerManager = static::getContainer()->get(QnaAnswerManager::class);
        self::assertInstanceOf(QnaAnswerManager::class, $answerManager);
        try {
            $answerManager->recordAnswer($expert, $question->getId(), 'Yetkisiz yanit denemesi');
            self::fail('Fail-closed resolver must block expert answer without admin-verified subject scope.');
        } catch (QnaException $exception) {
            self::assertSame(QnaException::REASON_UNAUTHORIZED, $exception->getReason());
        }
    }

    public function testSingleAnswerAtomicityDuplicateRejectionScopeIsolationAndAdminSummary(): void
    {
        $world = $this->seedPlatformAndInstitutionWorld('qna_ans');
        $questionManager = static::getContainer()->get(QnaQuestionManager::class);
        self::assertInstanceOf(QnaQuestionManager::class, $questionManager);

        $question = $questionManager->create(
            $world['student'],
            $world['platformSubject']->getSlug(),
            $world['platformUnit']->getSlug(),
            $world['platformTopic']->getSlug(),
            'Uzun soru metni: iki basamakli sayilari nasil toplariz?',
        );

        $expertSubjectA = $this->createUser('qna-exp-a@example.com', UserRole::ExpertTeacher);
        $expertSecondA = $this->createUser('qna-exp-a2@example.com', UserRole::ExpertTeacher);
        $expertSubjectB = $this->createUser('qna-exp-b@example.com', UserRole::ExpertTeacher);

        $subjectAId = $world['subject']->getId();
        $subjectBId = $world['otherSubject']->getId();
        $scopedResolver = new class($expertSubjectA->getId(), $expertSecondA->getId(), $expertSubjectB->getId(), $subjectAId, $subjectBId) implements QnaExpertScopeResolverInterface {
            public function __construct(
                private readonly Uuid $expA,
                private readonly Uuid $expA2,
                private readonly Uuid $expB,
                private readonly Uuid $subA,
                private readonly Uuid $subB,
            ) {
            }

            public function resolve(User $actor): QnaExpertScopeDecision
            {
                if ($actor->getId()->equals($this->expA) || $actor->getId()->equals($this->expA2)) {
                    return QnaExpertScopeDecision::allowSubjects([$this->subA]);
                }
                if ($actor->getId()->equals($this->expB)) {
                    return QnaExpertScopeDecision::allowSubjects([$this->subB]);
                }

                return QnaExpertScopeDecision::denied();
            }

            public function canAccessQuestion(User $actor, QnaQuestion $question): bool
            {
                if (QnaQuestionScope::Platform !== $question->getScope()) {
                    return false;
                }
                $decision = $this->resolve($actor);
                foreach ($decision->subjectIds as $allowed) {
                    if ($allowed->equals($question->getCanonicalSubject()->getId())) {
                        return true;
                    }
                }

                return false;
            }
        };

        $answerRepo = static::getContainer()->get(QnaAnswerRepository::class);
        self::assertInstanceOf(QnaAnswerRepository::class, $answerRepo);
        $freshUsers = static::getContainer()->get(FreshUserLoader::class);
        self::assertInstanceOf(FreshUserLoader::class, $freshUsers);
        $activeUsers = static::getContainer()->get(ActiveVerifiedUserPolicy::class);
        self::assertInstanceOf(ActiveVerifiedUserPolicy::class, $activeUsers);
        $audit = static::getContainer()->get(SecurityAuditRecorder::class);
        self::assertInstanceOf(SecurityAuditRecorder::class, $audit);
        $clock = static::getContainer()->get(ClockInterface::class);
        self::assertInstanceOf(ClockInterface::class, $clock);
        $limiter = static::getContainer()->get('limiter.qna_answer_record');
        self::assertInstanceOf(RateLimiterFactory::class, $limiter);

        $expertQuery = new QnaExpertQuery($this->em, $scopedResolver, $answerRepo);
        $answerManager = new QnaAnswerManager(
            $this->em,
            $freshUsers,
            $activeUsers,
            $scopedResolver,
            $answerRepo,
            $audit,
            $clock,
            $limiter,
        );

        // Expert scoped to Subject B cannot see or answer Subject A question.
        $bList = $expertQuery->listForExpert($expertSubjectB);
        self::assertCount(0, $bList['rows']);
        self::assertNull($expertQuery->detailForExpert($expertSubjectB, $question->getId()));
        try {
            $answerManager->recordAnswer($expertSubjectB, $question->getId(), 'Farkli ders uzmani denemesi');
            self::fail('Cross-subject expert must be denied.');
        } catch (QnaException $exception) {
            self::assertSame(QnaException::REASON_UNAUTHORIZED, $exception->getReason());
        }

        // Expert A sees pending question, records first answer.
        $aPending = $expertQuery->listForExpert($expertSubjectA, 'pending');
        self::assertSame(1, $aPending['pending_count']);
        self::assertCount(1, $aPending['rows']);

        $firstAnswerText = 'Birlikleri birler basamaginda, onluklari onlar basamaginda toplayabilirsin.';
        $recorded = $answerManager->recordAnswer($expertSubjectA, $question->getId(), $firstAnswerText);
        self::assertSame($firstAnswerText, $recorded->getAnswerText());

        $aAnswered = $expertQuery->listForExpert($expertSubjectA, 'answered');
        self::assertSame(0, $aAnswered['pending_count']);
        self::assertSame(1, $aAnswered['answered_count']);
        self::assertCount(1, $aAnswered['rows']);

        // Student sees answered state + exact answer.
        $studentQuery = static::getContainer()->get(QnaStudentQuery::class);
        self::assertInstanceOf(QnaStudentQuery::class, $studentQuery);
        $studentDetail = $studentQuery->detailForStudent($world['student'], $question->getId());
        self::assertNotNull($studentDetail);
        self::assertTrue($studentDetail->answered);
        self::assertSame('Yanıtlandı', $studentDetail->statusLabel);
        self::assertSame($firstAnswerText, $studentDetail->answerText);

        // Second expert / double submit must fail cleanly without overwriting first answer.
        try {
            $answerManager->recordAnswer($expertSecondA, $question->getId(), 'Ikinci uzman ezme denemesi');
            self::fail('Second answer must fail.');
        } catch (QnaException $exception) {
            self::assertSame(QnaException::REASON_ALREADY_ANSWERED, $exception->getReason());
        }

        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM qna_answers'));
        self::assertSame($firstAnswerText, $this->em->getConnection()->fetchOne('SELECT answer_text FROM qna_answers LIMIT 1'));

        // Database-level UNIQUE(question_id) also blocks direct duplicate inserts.
        $caughtUnique = false;
        try {
            $this->em->getConnection()->executeStatement(
                'INSERT INTO qna_answers (id, question_id, answered_by_id, answer_text, created_at) VALUES (:id, :qid, :uid, :txt, UTC_TIMESTAMP())',
                [
                    'id' => (new UuidV7())->toBinary(),
                    'qid' => $question->getId()->toBinary(),
                    'uid' => $expertSecondA->getId()->toBinary(),
                    'txt' => 'Direct SQL duplicate attempt',
                ],
            );
        } catch (UniqueConstraintViolationException) {
            $caughtUnique = true;
        }
        self::assertTrue($caughtUnique, 'DB UNIQUE(question_id) must reject second answer row.');

        // Audit metadata contains zero answer/question text or student PII.
        $answerAudit = $this->em->getConnection()->fetchOne(
            'SELECT metadata FROM security_audit_events WHERE action = :action ORDER BY occurred_at DESC LIMIT 1',
            ['action' => SecurityAuditAction::QnaAnswerRecorded->value],
        );
        self::assertIsString($answerAudit);
        self::assertStringNotContainsString('Birlikleri', $answerAudit);
        self::assertStringNotContainsString('iki basamakli', $answerAudit);

        // AdminQnaOverviewRow exposes zero PII or private text fields.
        $ref = new \ReflectionClass(AdminQnaOverviewRow::class);
        foreach ($ref->getProperties() as $prop) {
            self::assertDoesNotMatchRegularExpression('/student|email|question|answerText/i', $prop->getName());
        }
    }

    /**
     * @return array{
     *     sa: User,
     *     admin: User,
     *     teacher: User,
     *     student: User,
     *     subject: Subject,
     *     otherSubject: Subject,
     *     platformSubject: CatalogSubject,
     *     platformUnit: CatalogUnit,
     *     platformTopic: CatalogTopic,
     *     lockedTopic: CatalogTopic,
     *     draftTopic: CatalogTopic,
     *     instCatalogSubject: CatalogSubject,
     *     instUnit: CatalogUnit,
     *     instTopic: CatalogTopic
     * }
     */
    private function seedPlatformAndInstitutionWorld(string $prefix): array
    {
        $sa = $this->createUser($prefix.'-sa@example.com', UserRole::SuperAdmin);
        $admin = $this->createUser($prefix.'-admin@example.com', UserRole::Admin);
        $teacher = $this->createUser($prefix.'-teacher@example.com', UserRole::Teacher);
        $owner = $this->createUser($prefix.'-owner@example.com', UserRole::InstitutionManager);
        $student = $this->createUser($prefix.'-student@example.com', UserRole::Student);

        $profiles = static::getContainer()->get(StudentProfileManager::class);
        self::assertInstanceOf(StudentProfileManager::class, $profiles);
        $dto = new StudentProfileRequest();
        $dto->gradeLevel = GradeLevel::Grade1;
        $profiles->completeOnboarding($student, $dto);

        $subjects = static::getContainer()->get(SubjectManager::class);
        self::assertInstanceOf(SubjectManager::class, $subjects);
        $subject = $subjects->create($sa, $prefix.'_math', 'Matematik', 'seed');
        $otherSubject = $subjects->create($sa, $prefix.'_sci', 'Fen Bilimleri', 'seed');

        $outcome = $this->seedOutcome($sa, $subject, $prefix.'_m');
        $instOutcome = $this->seedOutcome($sa, $otherSubject, $prefix.'_s');

        $catalog = static::getContainer()->get(CatalogWriteService::class);
        self::assertInstanceOf(CatalogWriteService::class, $catalog);

        $platformSubject = $catalog->createSubject(GradeLevel::Grade1, 'Matematik', null, 1, $prefix.'-mat');
        $catalog->assignCanonicalSubject($sa, $platformSubject->getId(), $subject->getId(), 'seed');
        $catalog->publishSubject($platformSubject->getId());
        $platformUnit = $catalog->createUnit($platformSubject->getId(), 'Sayılar', null, 0, $prefix.'-say');
        $catalog->publishUnit($platformUnit->getId());
        $platformTopic = $catalog->createTopic($platformUnit->getId(), 'Toplama', null, 0, 15, $prefix.'-top');
        $catalog->publishTopic($platformTopic->getId());
        $lockedTopic = $catalog->createTopic($platformUnit->getId(), 'Kilitli Konu', null, 1, 15, $prefix.'-locked');
        $catalog->publishTopic($lockedTopic->getId());
        $draftTopic = $catalog->createTopic($platformUnit->getId(), 'Taslak Konu', null, 2, 10, $prefix.'-draft');

        $contents = static::getContainer()->get(LearningContentManager::class);
        self::assertInstanceOf(LearningContentManager::class, $contents);
        $access = static::getContainer()->get(AccessPackageManager::class);
        self::assertInstanceOf(AccessPackageManager::class, $access);
        $placements = static::getContainer()->get(CatalogTopicLessonManager::class);
        self::assertInstanceOf(CatalogTopicLessonManager::class, $placements);

        $platformLessonContent = $contents->createDraft(
            $teacher,
            LearningContentScope::Platform,
            null,
            $subject,
            GradeLevel::Grade1,
            LearningContentType::TopicExplanation,
            $prefix.'_lc_plat',
            'Toplama Anlatimi',
            null,
            LearningContentDocument::paragraph('Anlatim'),
            [['learningOutcome' => $outcome, 'isPrimary' => true]],
            'seed',
        );
        $contents->submitForReview($platformLessonContent, $teacher, 'seed');
        $contents->publish($platformLessonContent, $admin, 'seed');
        $access->setLearningContentAccessPolicy($platformLessonContent, $admin, ResourceAccessClass::Free, 'seed');
        $placement = $placements->create($admin, $platformTopic->getId(), $platformLessonContent->getId(), 'Toplama Anlatimi', null, 0, 'seed', $prefix.'-lesson');
        $placements->publish($admin, $placement->getId(), 'seed');

        $lockedLessonContent = $contents->createDraft(
            $teacher,
            LearningContentScope::Platform,
            null,
            $subject,
            GradeLevel::Grade1,
            LearningContentType::TopicExplanation,
            $prefix.'_lc_locked',
            'Kilitli Anlatim',
            null,
            LearningContentDocument::paragraph('Kilitli'),
            [['learningOutcome' => $outcome, 'isPrimary' => true]],
            'seed',
        );
        $contents->submitForReview($lockedLessonContent, $teacher, 'seed');
        $contents->publish($lockedLessonContent, $admin, 'seed');
        $access->setLearningContentAccessPolicy($lockedLessonContent, $admin, ResourceAccessClass::EntitlementRequired, 'seed');
        $lockedPlacement = $placements->create($admin, $lockedTopic->getId(), $lockedLessonContent->getId(), 'Kilitli Anlatim', null, 0, 'seed', $prefix.'-locked-lesson');
        $placements->publish($admin, $lockedPlacement->getId(), 'seed');

        // Institution-only content placed on another topic (student is enrolled in institution).
        $instCreator = static::getContainer()->get(InstitutionCreator::class);
        self::assertInstanceOf(InstitutionCreator::class, $instCreator);
        $instStatus = static::getContainer()->get(InstitutionStatusManager::class);
        self::assertInstanceOf(InstitutionStatusManager::class, $instStatus);
        $memberships = static::getContainer()->get(InstitutionMembershipManager::class);
        self::assertInstanceOf(InstitutionMembershipManager::class, $memberships);

        $institution = $instCreator->create($sa, $owner, 'Qna Kurum '.$prefix, InstitutionType::School, 'seed');
        $instStatus->activate($institution, $sa, 'seed');
        $memberships->addMember($institution, $owner, $teacher, InstitutionMembershipRole::Teacher, 'seed');
        $memberships->addMember($institution, $owner, $student, InstitutionMembershipRole::Student, 'seed');

        $instCatalogSubject = $catalog->createSubject(GradeLevel::Grade1, 'Fen', null, 2, $prefix.'-fen');
        $catalog->assignCanonicalSubject($sa, $instCatalogSubject->getId(), $otherSubject->getId(), 'seed');
        $catalog->publishSubject($instCatalogSubject->getId());
        $instUnit = $catalog->createUnit($instCatalogSubject->getId(), 'Madde', null, 0, $prefix.'-mad');
        $catalog->publishUnit($instUnit->getId());
        $instTopic = $catalog->createTopic($instUnit->getId(), 'Kurum Konu', null, 0, 10, $prefix.'-inst-top');
        $catalog->publishTopic($instTopic->getId());

        $instContent = $contents->createDraft(
            $teacher,
            LearningContentScope::Institution,
            $institution,
            $otherSubject,
            GradeLevel::Grade1,
            LearningContentType::TopicExplanation,
            $prefix.'_lc_inst',
            'Kurum Anlatimi',
            null,
            LearningContentDocument::paragraph('Kurum'),
            [['learningOutcome' => $instOutcome, 'isPrimary' => true]],
            'seed',
        );
        $contents->submitForReview($instContent, $teacher, 'seed');
        $contents->publish($instContent, $owner, 'seed');

        return [
            'sa' => $sa,
            'admin' => $admin,
            'teacher' => $teacher,
            'student' => $student,
            'subject' => $subject,
            'otherSubject' => $otherSubject,
            'platformSubject' => $platformSubject,
            'platformUnit' => $platformUnit,
            'platformTopic' => $platformTopic,
            'lockedTopic' => $lockedTopic,
            'draftTopic' => $draftTopic,
            'instCatalogSubject' => $instCatalogSubject,
            'instUnit' => $instUnit,
            'instTopic' => $instTopic,
        ];
    }

    private function seedOutcome(User $sa, Subject $subject, string $prefix): CurriculumLearningOutcome
    {
        $programs = static::getContainer()->get(CurriculumProgramManager::class);
        self::assertInstanceOf(CurriculumProgramManager::class, $programs);
        $units = static::getContainer()->get(CurriculumUnitManager::class);
        self::assertInstanceOf(CurriculumUnitManager::class, $units);
        $topics = static::getContainer()->get(CurriculumTopicManager::class);
        self::assertInstanceOf(CurriculumTopicManager::class, $topics);
        $outcomes = static::getContainer()->get(CurriculumLearningOutcomeManager::class);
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
        foreach (['institution_memberships', 'institutions', 'users'] as $table) {
            if ($sm->tablesExist([$table])) {
                $conn->executeStatement('DELETE FROM '.$table);
            }
        }
    }
}
