<?php

declare(strict_types=1);

namespace App\Tests\Service\Qna;

use App\Dto\AdminQnaOverviewRow;
use App\Dto\StudentProfileRequest;
use App\Dto\TeacherProfessionalProfileRequest;
use App\Entity\CatalogSubject;
use App\Entity\CatalogTopic;
use App\Entity\CatalogUnit;
use App\Entity\CurriculumLearningOutcome;
use App\Entity\Institution;
use App\Entity\Subject;
use App\Entity\User;
use App\Enum\CurriculumStatus;
use App\Enum\GradeLevel;
use App\Enum\InstitutionMembershipRole;
use App\Enum\InstitutionType;
use App\Enum\LearningContentScope;
use App\Enum\LearningContentType;
use App\Enum\QnaExpertSubjectAssignmentStatus;
use App\Enum\QnaQuestionScope;
use App\Enum\QnaQuestionStatus;
use App\Enum\ResourceAccessClass;
use App\Enum\SecurityAuditAction;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Exception\QnaException;
use App\LearningContent\Content\LearningContentDocument;
use App\Repository\CurriculumProgramRepository;
use App\Repository\UserRepository;
use App\Service\AcademicYearManager;
use App\Service\AccessPackageManager;
use App\Service\CatalogTopicLessonManager;
use App\Service\CatalogWriteService;
use App\Service\ClassroomCourseManager;
use App\Service\ClassroomManager;
use App\Service\CourseTeacherAssignmentManager;
use App\Service\CurriculumLearningOutcomeManager;
use App\Service\CurriculumProgramManager;
use App\Service\CurriculumTopicManager;
use App\Service\CurriculumUnitManager;
use App\Service\InstitutionCreator;
use App\Service\InstitutionMembershipManager;
use App\Service\InstitutionStatusManager;
use App\Service\LearningContentManager;
use App\Service\Qna\DoctrineQnaExpertScopeResolver;
use App\Service\Qna\QnaAnswerManager;
use App\Service\Qna\QnaExpertAssignmentManager;
use App\Service\Qna\QnaExpertQuery;
use App\Service\Qna\QnaQuestionManager;
use App\Service\Qna\QnaStudentQuery;
use App\Service\Qna\QnaText;
use App\Service\StudentProfileManager;
use App\Service\SubjectManager;
use App\Service\TeacherProfessionalProfileManager;
use App\Service\UserFactory;
use App\Tests\Support\AccessEntitlementDbCleanup;
use App\Tests\Support\LearningContentDbCleanup;
use App\Tests\Support\QnaDbCleanup;
use App\Tests\Support\QuestionBankDbCleanup;
use App\Tests\Support\SchoolListFixtures;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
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

    public function testDailyQuestionLimitIsPerStudentAndIstanbulDay(): void
    {
        $world = $this->seedPlatformAndInstitutionWorld('qna_day');
        $manager = static::getContainer()->get(QnaQuestionManager::class);
        self::assertInstanceOf(QnaQuestionManager::class, $manager);

        for ($i = 1; $i <= QnaQuestionManager::DAILY_QUESTION_LIMIT; ++$i) {
            $created = $manager->create(
                $world['student'],
                $world['platformSubject']->getSlug(),
                $world['platformUnit']->getSlug(),
                $world['platformTopic']->getSlug(),
                'Gunluk sinir sorusu '.$i.' metni',
            );
            self::assertSame(QnaQuestionStatus::Pending, $created->getStatus());
        }

        try {
            $manager->create(
                $world['student'],
                $world['platformSubject']->getSlug(),
                $world['platformUnit']->getSlug(),
                $world['platformTopic']->getSlug(),
                'On birinci gunluk soru metni',
            );
            self::fail('The eleventh question of the Istanbul day must be rejected.');
        } catch (QnaException $exception) {
            self::assertSame(QnaException::REASON_RATE_LIMITED, $exception->getReason());
            self::assertStringContainsString('Bugünkü soru hakkın doldu', $exception->getMessage());
        }
    }

    public function testDoctrineExpertScopeResolverFailsClosedWithSelfProfileAndInstitutionCourseAssignment(): void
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

        // Expert edits self-service professional profile AND holds an institution ClassroomCourse assignment.
        $expert = $this->createUser('qna-expert-prof@example.com', UserRole::ExpertTeacher);
        $profileManager = static::getContainer()->get(TeacherProfessionalProfileManager::class);
        self::assertInstanceOf(TeacherProfessionalProfileManager::class, $profileManager);
        $req = new TeacherProfessionalProfileRequest();
        $req->subject = $world['subject'];
        $req->gradeLevels = [GradeLevel::Grade1];
        $chain = SchoolListFixtures::schoolChainIds($this->em);
        $req->provinceId = $chain['province'];
        $req->districtId = $chain['district'];
        $req->schoolId = $chain['school'];
        $profileManager->save($expert, $req);
        SchoolListFixtures::completeTeacher($this->em, $expert);

        $memberships = static::getContainer()->get(InstitutionMembershipManager::class);
        self::assertInstanceOf(InstitutionMembershipManager::class, $memberships);
        $yearMgr = static::getContainer()->get(AcademicYearManager::class);
        self::assertInstanceOf(AcademicYearManager::class, $yearMgr);
        $clsMgr = static::getContainer()->get(ClassroomManager::class);
        self::assertInstanceOf(ClassroomManager::class, $clsMgr);
        $courseMgr = static::getContainer()->get(ClassroomCourseManager::class);
        self::assertInstanceOf(ClassroomCourseManager::class, $courseMgr);
        $ctMgr = static::getContainer()->get(CourseTeacherAssignmentManager::class);
        self::assertInstanceOf(CourseTeacherAssignmentManager::class, $ctMgr);
        $programs = static::getContainer()->get(CurriculumProgramRepository::class);
        self::assertInstanceOf(CurriculumProgramRepository::class, $programs);

        $inst = $this->em->getRepository(Institution::class)->findOneBy([]);
        self::assertNotNull($inst);
        $publishedProgram = $programs->findOneBy(['subject' => $world['subject'], 'status' => CurriculumStatus::Published]);
        self::assertNotNull($publishedProgram);

        $expertMembership = $memberships->addMember($inst, $world['owner'], $expert, InstitutionMembershipRole::Teacher, 'seed');
        $year = $yearMgr->createPlanned($inst, $world['sa'], '2026-2027', new \DateTimeImmutable('2026-09-01'), new \DateTimeImmutable('2027-06-30'), 'seed');
        $yearMgr->activate($year, $world['sa'], 'seed');
        $classroom = $clsMgr->create($year, $world['sa'], '1-A', GradeLevel::Grade1, 'seed', 'A');
        $course = $courseMgr->create($classroom, $world['sa'], $world['subject'], $publishedProgram, 'seed');
        $ctMgr->assign($course, $world['sa'], $expertMembership, 'seed');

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
            self::fail('Fail-closed resolver must block expert answer without admin-verified platform assignment.');
        } catch (QnaException $exception) {
            self::assertSame(QnaException::REASON_UNAUTHORIZED, $exception->getReason());
        }
    }

    public function testAssignmentManagerValidationDuplicateGuardAuditAndNonDestructiveRevoke(): void
    {
        $world = $this->seedPlatformAndInstitutionWorld('qna_assign');
        $assignmentManager = static::getContainer()->get(QnaExpertAssignmentManager::class);
        self::assertInstanceOf(QnaExpertAssignmentManager::class, $assignmentManager);

        $expert = $this->createUser('qna-assign-exp@example.com', UserRole::ExpertTeacher);
        $unverifiedExpert = $this->createUser('qna-assign-unver@example.com', UserRole::ExpertTeacher, verified: false);
        $inactiveExpert = $this->createUser('qna-assign-inact@example.com', UserRole::ExpertTeacher);
        $inactiveExpert->transitionTo(UserStatus::Suspended);
        $this->em->flush();

        $inactiveSubject = static::getContainer()->get(SubjectManager::class);
        self::assertInstanceOf(SubjectManager::class, $inactiveSubject);
        $archivedSub = $inactiveSubject->create($world['sa'], 'qna_arch_sub', 'Arsiv Ders', 'seed');
        $inactiveSubject->archive($archivedSub, $world['sa'], 'seed');

        // Unauthorized actors (Admin, Expert, Teacher) cannot assign.
        foreach ([$world['admin'], $expert, $world['teacher']] as $deniedActor) {
            try {
                $assignmentManager->assign($deniedActor->getId(), $expert->getId(), $world['subject']->getId());
                self::fail('Non-SuperAdmin must not assign Q&A expert scope.');
            } catch (QnaException $exception) {
                self::assertSame(QnaException::REASON_UNAUTHORIZED, $exception->getReason());
            }
        }

        // Ineligible targets / inactive subjects are rejected.
        foreach ([
            [$unverifiedExpert->getId(), $world['subject']->getId()],
            [$inactiveExpert->getId(), $world['subject']->getId()],
            [$world['teacher']->getId(), $world['subject']->getId()],
            [$world['student']->getId(), $world['subject']->getId()],
            [$expert->getId(), $archivedSub->getId()],
            [new UuidV7(), $world['subject']->getId()],
            [$expert->getId(), new UuidV7()],
        ] as [$targetId, $subId]) {
            try {
                $assignmentManager->assign($world['sa']->getId(), $targetId, $subId);
                self::fail('Ineligible target or inactive subject must be rejected.');
            } catch (QnaException $exception) {
                self::assertSame(QnaException::REASON_INVALID_ASSIGNMENT, $exception->getReason());
            }
        }

        // SuperAdmin creates assignment -> created = true; duplicate call -> created = false, single active row.
        $first = $assignmentManager->assign($world['sa']->getId(), $expert->getId(), $world['subject']->getId());
        self::assertTrue($first->created);
        self::assertSame(QnaExpertSubjectAssignmentStatus::Active, $first->assignment->getStatus());

        $duplicate = $assignmentManager->assign($world['sa']->getId(), $expert->getId(), $world['subject']->getId());
        self::assertFalse($duplicate->created);
        self::assertSame($first->assignment->getId()->toRfc4122(), $duplicate->assignment->getId()->toRfc4122());

        self::assertSame(1, (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM qna_expert_subject_assignments WHERE status = :st',
            ['st' => QnaExpertSubjectAssignmentStatus::Active->value],
        ));
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM qna_expert_subject_active_guards',
        ));

        // Guard PK blocks raw concurrent SQL duplicate insert.
        $caughtUnique = false;
        try {
            $this->em->getConnection()->executeStatement(
                'INSERT INTO qna_expert_subject_active_guards (expert_id, canonical_subject_id, assignment_id) VALUES (:e, :s, :a)',
                [
                    'e' => $expert->getId()->toBinary(),
                    's' => $world['subject']->getId()->toBinary(),
                    'a' => $first->assignment->getId()->toBinary(),
                ],
            );
        } catch (UniqueConstraintViolationException) {
            $caughtUnique = true;
        }
        self::assertTrue($caughtUnique, 'Guard composite PK must reject duplicate active expert-subject pair.');

        // Non-SuperAdmin cannot revoke.
        foreach ([$world['admin'], $expert] as $deniedActor) {
            try {
                $assignmentManager->revoke($deniedActor->getId(), $first->assignment->getId());
                self::fail('Non-SuperAdmin must not revoke Q&A expert scope.');
            } catch (QnaException $exception) {
                self::assertSame(QnaException::REASON_UNAUTHORIZED, $exception->getReason());
            }
        }

        // SuperAdmin revokes -> guard removed, assignment row kept with status=revoked, second revoke is no-op false.
        self::assertTrue($assignmentManager->revoke($world['sa']->getId(), $first->assignment->getId()));
        self::assertFalse($assignmentManager->revoke($world['sa']->getId(), $first->assignment->getId()));
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM qna_expert_subject_active_guards'));
        self::assertSame(
            QnaExpertSubjectAssignmentStatus::Revoked->value,
            $this->em->getConnection()->fetchOne('SELECT status FROM qna_expert_subject_assignments WHERE id = :id', ['id' => $first->assignment->getId()->toBinary()]),
        );

        // Re-assigning after revoke creates a fresh active assignment cleanly while retaining history.
        $reassigned = $assignmentManager->assign($world['sa']->getId(), $expert->getId(), $world['subject']->getId());
        self::assertTrue($reassigned->created);
        self::assertNotSame($first->assignment->getId()->toRfc4122(), $reassigned->assignment->getId()->toRfc4122());
        self::assertSame(2, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM qna_expert_subject_assignments'));

        // Audit records contain only IDs/statuses and zero emails/names/raw text.
        $assignAudit = $this->em->getConnection()->fetchOne(
            'SELECT metadata FROM security_audit_events WHERE action = :action ORDER BY occurred_at DESC LIMIT 1',
            ['action' => SecurityAuditAction::QnaExpertSubjectAssigned->value],
        );
        $revokeAudit = $this->em->getConnection()->fetchOne(
            'SELECT metadata FROM security_audit_events WHERE action = :action ORDER BY occurred_at DESC LIMIT 1',
            ['action' => SecurityAuditAction::QnaExpertSubjectRevoked->value],
        );
        self::assertIsString($assignAudit);
        self::assertIsString($revokeAudit);
        self::assertStringNotContainsString('qna-assign-exp@example.com', $assignAudit);
        self::assertStringNotContainsString('qna-assign-exp@example.com', $revokeAudit);
    }

    public function testRealDbScopeResolverAnswerAtomicityCrossSubjectIsolationAndRevoke(): void
    {
        $world = $this->seedPlatformAndInstitutionWorld('qna_ans');
        $questionManager = static::getContainer()->get(QnaQuestionManager::class);
        $assignmentManager = static::getContainer()->get(QnaExpertAssignmentManager::class);
        $expertQuery = static::getContainer()->get(QnaExpertQuery::class);
        $answerManager = static::getContainer()->get(QnaAnswerManager::class);
        $resolver = static::getContainer()->get(DoctrineQnaExpertScopeResolver::class);
        $studentQuery = static::getContainer()->get(QnaStudentQuery::class);

        self::assertInstanceOf(QnaQuestionManager::class, $questionManager);
        self::assertInstanceOf(QnaExpertAssignmentManager::class, $assignmentManager);
        self::assertInstanceOf(QnaExpertQuery::class, $expertQuery);
        self::assertInstanceOf(QnaAnswerManager::class, $answerManager);
        self::assertInstanceOf(DoctrineQnaExpertScopeResolver::class, $resolver);
        self::assertInstanceOf(QnaStudentQuery::class, $studentQuery);

        $q1 = $questionManager->create(
            $world['student'],
            $world['platformSubject']->getSlug(),
            $world['platformUnit']->getSlug(),
            $world['platformTopic']->getSlug(),
            'Uzun soru metni: iki basamakli sayilari nasil toplariz?',
        );
        $q2 = $questionManager->create(
            $world['student'],
            $world['platformSubject']->getSlug(),
            $world['platformUnit']->getSlug(),
            $world['platformTopic']->getSlug(),
            'Ikinci bekleyen soru: eldeli toplama ornegi nedir?',
        );

        $expertSubjectA = $this->createUser('qna-exp-a@example.com', UserRole::ExpertTeacher);
        $expertSecondA = $this->createUser('qna-exp-a2@example.com', UserRole::ExpertTeacher);
        $expertSubjectB = $this->createUser('qna-exp-b@example.com', UserRole::ExpertTeacher);

        $assignA = $assignmentManager->assign($world['sa']->getId(), $expertSubjectA->getId(), $world['subject']->getId());
        $assignmentManager->assign($world['sa']->getId(), $expertSecondA->getId(), $world['subject']->getId());
        $assignmentManager->assign($world['sa']->getId(), $expertSubjectB->getId(), $world['otherSubject']->getId());

        // Expert scoped to Subject B cannot see or answer Subject A questions.
        $bList = $expertQuery->listForExpert($expertSubjectB);
        self::assertCount(0, $bList['rows']);
        self::assertNull($expertQuery->detailForExpert($expertSubjectB, $q1->getId()));
        try {
            $answerManager->recordAnswer($expertSubjectB, $q1->getId(), 'Farkli ders uzmani denemesi');
            self::fail('Cross-subject expert must be denied.');
        } catch (QnaException $exception) {
            self::assertSame(QnaException::REASON_UNAUTHORIZED, $exception->getReason());
        }

        // Expert A sees pending questions via real DB assignment, records single answer on q1.
        $aPending = $expertQuery->listForExpert($expertSubjectA, 'pending');
        self::assertSame(2, $aPending['pending_count']);
        self::assertCount(2, $aPending['rows']);
        // Workspace home asks for a capped list: rows shrink, the scoped total does not.
        $aCapped = $expertQuery->listForExpert($expertSubjectA, 'pending', 1);
        self::assertSame(2, $aCapped['pending_count']);
        self::assertCount(1, $aCapped['rows']);
        self::assertSame($aPending['rows'][0]->id, $aCapped['rows'][0]->id);
        self::assertCount(0, $expertQuery->listForExpert($expertSubjectB, 'pending', 5)['rows']);

        $firstAnswerText = 'Birlikleri birler basamaginda, onluklari onlar basamaginda toplayabilirsin.';
        $recorded = $answerManager->recordAnswer($expertSubjectA, $q1->getId(), $firstAnswerText);
        self::assertSame($firstAnswerText, $recorded->getAnswerText());

        $aAnswered = $expertQuery->listForExpert($expertSubjectA, 'answered');
        self::assertSame(1, $aAnswered['pending_count']);
        self::assertSame(1, $aAnswered['answered_count']);
        self::assertCount(1, $aAnswered['rows']);

        // Student sees answered state + exact answer.
        $studentDetail = $studentQuery->detailForStudent($world['student'], $q1->getId());
        self::assertNotNull($studentDetail);
        self::assertTrue($studentDetail->answered);
        self::assertSame('Yanıtlandı', $studentDetail->statusLabel);
        self::assertSame($firstAnswerText, $studentDetail->answerText);

        // Second expert / double submit must fail cleanly without overwriting first answer.
        try {
            $answerManager->recordAnswer($expertSecondA, $q1->getId(), 'Ikinci uzman ezme denemesi');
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
                    'qid' => $q1->getId()->toBinary(),
                    'uid' => $expertSecondA->getId()->toBinary(),
                    'txt' => 'Direct SQL duplicate attempt',
                ],
            );
        } catch (UniqueConstraintViolationException) {
            $caughtUnique = true;
        }
        self::assertTrue($caughtUnique, 'DB UNIQUE(question_id) must reject second answer row.');

        // SuperAdmin revokes Expert A's assignment: queue & pending q2 access immediately close,
        // while student STILL retains q1 answer & question!
        self::assertTrue($assignmentManager->revoke($world['sa']->getId(), $assignA->assignment->getId()));
        $afterRevokeScope = $resolver->resolve($expertSubjectA);
        self::assertFalse($afterRevokeScope->hasAuthorizedSubjects());
        self::assertFalse($resolver->canAccessQuestion($expertSubjectA, $q2));
        self::assertCount(0, $expertQuery->listForExpert($expertSubjectA)['rows']);

        try {
            $answerManager->recordAnswer($expertSubjectA, $q2->getId(), 'Iptal sonrasi yanit denemesi');
            self::fail('Revoked expert must be denied on pending question.');
        } catch (QnaException $exception) {
            self::assertSame(QnaException::REASON_UNAUTHORIZED, $exception->getReason());
        }

        $studentDetailAfterRevoke = $studentQuery->detailForStudent($world['student'], $q1->getId());
        self::assertNotNull($studentDetailAfterRevoke);
        self::assertTrue($studentDetailAfterRevoke->answered);
        self::assertSame($firstAnswerText, $studentDetailAfterRevoke->answerText);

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

    public function testConcurrentRevokeCommittedMidTransactionBlocksAnswerViaCurrentRead(): void
    {
        $world = $this->seedPlatformAndInstitutionWorld('qna_conc');
        $questionManager = static::getContainer()->get(QnaQuestionManager::class);
        $assignmentManager = static::getContainer()->get(QnaExpertAssignmentManager::class);
        $answerManager = static::getContainer()->get(QnaAnswerManager::class);
        self::assertInstanceOf(QnaQuestionManager::class, $questionManager);
        self::assertInstanceOf(QnaExpertAssignmentManager::class, $assignmentManager);
        self::assertInstanceOf(QnaAnswerManager::class, $answerManager);

        $question = $questionManager->create(
            $world['student'],
            $world['platformSubject']->getSlug(),
            $world['platformUnit']->getSlug(),
            $world['platformTopic']->getSlug(),
            'Es zamanli iptal testi icin platform sorusu',
        );

        $expert = $this->createUser('qna-conc-exp@example.com', UserRole::ExpertTeacher);
        $assignment = $assignmentManager->assign($world['sa']->getId(), $expert->getId(), $world['subject']->getId());
        $this->em->clear();

        // Simulate transaction 1 starting under REPEATABLE READ and pinning its MVCC snapshot
        // while the assignment still appears active.
        $conn1 = $this->em->getConnection();
        $conn1->beginTransaction();
        $snapshotStatus = $conn1->fetchOne(
            'SELECT status FROM qna_expert_subject_assignments WHERE id = :id',
            ['id' => $assignment->assignment->getId()->toBinary()],
        );
        self::assertSame(QnaExpertSubjectAssignmentStatus::Active->value, $snapshotStatus);

        // Meanwhile, an independent transaction (connection 2) commits revocation.
        $conn2 = DriverManager::getConnection($conn1->getParams());
        try {
            $conn2->beginTransaction();
            $conn2->executeStatement(
                'UPDATE qna_expert_subject_assignments SET status = :rev, revoked_by_id = :rb, revoked_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = :id',
                [
                    'rev' => QnaExpertSubjectAssignmentStatus::Revoked->value,
                    'rb' => $world['sa']->getId()->toBinary(),
                    'id' => $assignment->assignment->getId()->toBinary(),
                ],
            );
            $conn2->executeStatement(
                'DELETE FROM qna_expert_subject_active_guards WHERE assignment_id = :id',
                ['id' => $assignment->assignment->getId()->toBinary()],
            );
            $conn2->commit();
        } finally {
            $conn2->close();
        }

        // Plain snapshot read in conn1 still sees stale 'active', proving REPEATABLE READ risk without locking read.
        self::assertSame(
            QnaExpertSubjectAssignmentStatus::Active->value,
            $conn1->fetchOne(
                'SELECT status FROM qna_expert_subject_assignments WHERE id = :id',
                ['id' => $assignment->assignment->getId()->toBinary()],
            ),
        );

        // QnaAnswerManager runs inside conn1's transaction where DoctrineQnaExpertScopeResolver performs
        // a PESSIMISTIC_READ (LOCK IN SHARE MODE) current read, observes committed 'revoked', and fails closed.
        try {
            $answerManager->recordAnswer($expert, $question->getId(), 'Gecikmis es zamanli yanit');
            self::fail('In-flight answer must fail closed once concurrent revoke commits.');
        } catch (QnaException $exception) {
            self::assertSame(QnaException::REASON_UNAUTHORIZED, $exception->getReason());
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

    /**
     * @return array{
     *     sa: User,
     *     admin: User,
     *     teacher: User,
     *     owner: User,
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
        SchoolListFixtures::assignStudentSchool($this->em, $student);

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
            'owner' => $owner,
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
        if ($conn->isTransactionActive()) {
            $conn->rollBack();
        }
        $sm = $conn->createSchemaManager();
        QnaDbCleanup::deleteAll($conn);
        foreach ([
            'course_teacher_active_guards',
            'course_teacher_assignments',
            'classroom_course_active_guards',
            'classroom_courses',
            'classrooms',
            'institution_active_academic_year_guards',
            'academic_years',
        ] as $table) {
            if ($sm->tablesExist([$table])) {
                $conn->executeStatement('DELETE FROM '.$table);
            }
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
        foreach (['institution_memberships', 'institutions', 'users'] as $table) {
            if ($sm->tablesExist([$table])) {
                $conn->executeStatement('DELETE FROM '.$table);
            }
        }
    }
}
