<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\CurriculumLearningOutcome;
use App\Entity\Institution;
use App\Entity\Question;
use App\Entity\QuestionReport;
use App\Entity\QuestionRevision;
use App\Entity\StoredMediaAsset;
use App\Entity\Subject;
use App\Entity\User;
use App\Enum\GradeLevel;
use App\Enum\InstitutionMembershipRole;
use App\Enum\InstitutionType;
use App\Enum\QuestionDifficulty;
use App\Enum\QuestionReportReason;
use App\Enum\QuestionScope;
use App\Enum\QuestionType;
use App\Enum\StoredMediaScanStatus;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Exception\QuestionException;
use App\Question\Content\QuestionContentDocument;
use App\Question\Image\QuestionImageRegistrar;
use App\Repository\CurriculumLearningOutcomeRepository;
use App\Repository\InstitutionRepository;
use App\Repository\SubjectRepository;
use App\Repository\UserRepository;
use App\Service\CurriculumLearningOutcomeManager;
use App\Service\CurriculumProgramManager;
use App\Service\CurriculumTopicManager;
use App\Service\CurriculumUnitManager;
use App\Service\InstitutionCreator;
use App\Service\InstitutionMembershipManager;
use App\Service\InstitutionStatusManager;
use App\Service\InstitutionWorkspaceQuery;
use App\Service\InvitationCodeDigestHasher;
use App\Service\QuestionManager;
use App\Service\SubjectManager;
use App\Service\UserAccountLifecycle;
use App\Service\UserFactory;
use App\Tests\Support\QuestionBankDbCleanup;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class InstitutionQuestionAuthoringHttpTest extends WebTestCase
{
    private const PASSWORD = 'Guclu-Parola-123!';

    protected function setUp(): void
    {
        $this->purge();
    }

    protected function tearDown(): void
    {
        $this->purge();
        parent::tearDown();
    }

    public function testAnnouncementsReachTheRightStudentsAndTeachers(): void
    {
        $this->bootPeople();
        $refs = $this->withKernel(function (): array {
            $c = static::getContainer();
            $years = $c->get(\App\Service\AcademicYearManager::class);
            $classrooms = $c->get(\App\Service\ClassroomManager::class);
            $enrollments = $c->get(\App\Service\ClassroomStudentEnrollmentManager::class);
            $teachers = $c->get(\App\Service\ClassroomTeacherAssignmentManager::class);
            $profiles = $c->get(\App\Service\StudentProfileManager::class);
            $hasher = $c->get(InvitationCodeDigestHasher::class);
            $em = $c->get(EntityManagerInterface::class);
            self::assertInstanceOf(\App\Service\AcademicYearManager::class, $years);
            self::assertInstanceOf(\App\Service\ClassroomManager::class, $classrooms);
            self::assertInstanceOf(\App\Service\ClassroomStudentEnrollmentManager::class, $enrollments);
            self::assertInstanceOf(\App\Service\ClassroomTeacherAssignmentManager::class, $teachers);
            self::assertInstanceOf(\App\Service\StudentProfileManager::class, $profiles);
            self::assertInstanceOf(InvitationCodeDigestHasher::class, $hasher);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $owner = $this->user('q-owner@example.com');
            $ada = $this->institution('Ada Koleji');
            $year = $years->createPlanned($ada, $owner, '2026-2027', new \DateTimeImmutable('2026-09-01'), new \DateTimeImmutable('2027-06-30'), 'setup');
            $years->activate($year, $owner, 'setup');
            $a = $classrooms->create($year, $owner, '3-A', GradeLevel::Grade3, 'setup', 'A');
            $b = $classrooms->create($year, $owner, '3-B', GradeLevel::Grade3, 'setup', 'B');
            $request = new \App\Dto\StudentProfileRequest();
            $request->gradeLevel = GradeLevel::Grade3;
            $profiles->completeOnboarding($this->user('q-student@example.com'), $request);
            $repo = $em->getRepository(\App\Entity\InstitutionMembership::class);
            $student = $repo->findOneBy(['user' => $this->user('q-student@example.com'), 'institution' => $ada]);
            $teacher = $repo->findOneBy(['user' => $this->user('q-teacher@example.com'), 'institution' => $ada]);
            self::assertInstanceOf(\App\Entity\InstitutionMembership::class, $student);
            self::assertInstanceOf(\App\Entity\InstitutionMembership::class, $teacher);
            $enrollments->enroll($a, $owner, $student, 'setup');
            $teachers->assign($b, $owner, $teacher, \App\Enum\TeacherAssignmentRole::cases()[0], 'setup');
            \App\Tests\Support\SchoolListFixtures::completeTeacher($em, $this->user('q-teacher@example.com'));
            \App\Tests\Support\SchoolListFixtures::assignStudentSchool($em, $this->user('q-student@example.com'));

            return ['a' => $hasher->workspaceReference('classroom', $a->getId()), 'b' => $hasher->workspaceReference('classroom', $b->getId())];
        });

        $teacher = $this->browser();
        $this->login($teacher, 'q-teacher@example.com');
        $teacher->request('GET', '/kurum/duyurular');
        self::assertResponseStatusCodeSame(403);

        $owner = $this->browser();
        $this->login($owner, 'q-owner@example.com');
        foreach ([
            ['Veli toplantisi Cuma', '', 'everyone'],
            ['3-A gezisi', $refs['a'], 'students'],
            ['Ogretmenler kurulu', '', 'teachers'],
            ['3-B sinavi', $refs['b'], 'students'],
        ] as [$title, $classroom, $audience]) {
            $crawler = $owner->request('GET', '/kurum/duyurular');
            self::assertResponseIsSuccessful();
            $owner->submit($crawler->filter('[data-testid="announcement-form"]')->form(['title' => $title, 'body' => $title.' ayrintilari', 'classroom' => $classroom, 'audience' => $audience]));
            self::assertResponseRedirects('/kurum/duyurular');
        }
        self::assertSame(4, $this->countTable('announcements'));
        // Bildirim: student gets "everyone" + the 3-A notice; teacher gets "everyone" + teachers-only.
        $notified = static fn (string $email): string => "SELECT COUNT(*) FROM user_notifications n JOIN users u ON u.id = n.recipient_id WHERE n.type = 'announcement_published' AND u.email = '".$email."'";
        self::assertSame(2, (int) $this->scalar($notified('q-student@example.com')));
        self::assertSame(2, (int) $this->scalar($notified('q-teacher@example.com')));
        self::assertSame(0, (int) $this->scalar($notified('q-owner@example.com')));
        self::assertSame(0, (int) $this->scalar($notified('q-bora@example.com')));

        $student = $this->browser();
        $this->login($student, 'q-student@example.com');
        $student->request('GET', '/ogrenci/duyurular');
        self::assertResponseIsSuccessful();
        $page = (string) $student->getResponse()->getContent();
        self::assertStringContainsString('Veli toplantisi Cuma', $page);
        self::assertStringContainsString('3-A gezisi', $page);
        self::assertStringNotContainsString('Ogretmenler kurulu', $page);
        self::assertStringNotContainsString('3-B sinavi', $page);

        $teacher = $this->browser();
        $this->login($teacher, 'q-teacher@example.com');
        $teacher->request('GET', '/ogretmen/duyurular');
        self::assertResponseIsSuccessful();
        $page = (string) $teacher->getResponse()->getContent();
        self::assertStringContainsString('Veli toplantisi Cuma', $page);
        self::assertStringContainsString('Ogretmenler kurulu', $page);
        self::assertStringNotContainsString('3-A gezisi', $page);
        self::assertStringNotContainsString('3-B sinavi', $page);

        $bora = $this->browser();
        $this->login($bora, 'q-bora@example.com');
        $bora->request('GET', '/kurum/duyurular');
        self::assertStringNotContainsString('Veli toplantisi Cuma', (string) $bora->getResponse()->getContent());

        $owner = $this->browser();
        $this->login($owner, 'q-owner@example.com');
        $crawler = $owner->request('GET', '/kurum/duyurular');
        $item = $crawler->filter('[data-testid="institution-announcements"] li')->reduce(static fn ($li): bool => str_contains($li->text(), 'Veli toplantisi Cuma'));
        $owner->submit($item->filter('form')->form());
        self::assertResponseRedirects('/kurum/duyurular');
        $student = $this->browser();
        $this->login($student, 'q-student@example.com');
        $student->request('GET', '/ogrenci/duyurular');
        self::assertStringNotContainsString('Veli toplantisi Cuma', (string) $student->getResponse()->getContent());
        self::assertSame(4, $this->auditCount('announcement_published'));
    }

    public function testSuperAdminSeesPerTeacherContentProduction(): void
    {
        $this->bootPeople();
        $refs = $this->seedCurriculum();
        $this->seedForeignQuestion($refs['outcome_id']);
        $this->withKernel(function (): void {
            $questions = static::getContainer()->get(QuestionManager::class);
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(QuestionManager::class, $questions);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $platform = $em->createQuery('SELECT q FROM '.Question::class." q WHERE q.scope = 'platform'")->getSingleResult();
            self::assertInstanceOf(Question::class, $platform);
            $questions->submitForReview($platform, $this->user('q-head@example.com'), 'review');
            $platform = $em->find(Question::class, $platform->getId());
            self::assertInstanceOf(Question::class, $platform);
            $questions->publish($platform, $this->user('q-sa@example.com'), 'publish');
        });

        $head = $this->browser();
        $this->login($head, 'q-head@example.com');
        $head->request('GET', '/yonetim/icerik-uretimi');
        self::assertResponseStatusCodeSame(403);

        $sa = $this->browser();
        $this->login($sa, 'q-sa@example.com');
        $crawler = $sa->request('GET', '/yonetim/icerik-uretimi');
        self::assertResponseIsSuccessful();
        $rows = [];
        foreach ($crawler->filter('[data-testid="content-production-table"] tbody tr') as $tr) {
            self::assertInstanceOf(\DOMElement::class, $tr);
            $cells = [];
            foreach ($tr->getElementsByTagName('td') as $td) {
                $metric = $td->getAttribute('data-metric');
                if ('' !== $metric) {
                    $cells[$metric] = trim((string) preg_replace('/\s+/', ' ', $td->textContent));
                }
            }
            $rows[$tr->getAttribute('data-role')] = $cells;
        }
        $order = array_keys(\App\Report\ContentProductionReport::COLUMNS);
        $inOrder = static fn (array $cells): array => array_map(static fn (string $key): string => $cells[$key] ?? '', $order);
        self::assertArrayHasKey('Baş öğretmen', $rows);
        self::assertSame(['1', '1', '0', '0', '0', '0', '0', '0', '0'], $inOrder($rows['Baş öğretmen']), 'Head teacher wrote and got one question published.');
        self::assertArrayHasKey('Süper admin', $rows);
        self::assertSame('1', $rows['Süper admin']['questions_approved'], 'Super admin approved one question.');
        self::assertStringNotContainsString('Yabanci soru', (string) $sa->getResponse()->getContent());

        $sa->request('GET', '/yonetim/icerik-uretimi.xlsx?baslangic=2000-01-01&bitis=2000-01-31');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('spreadsheetml', (string) $sa->getResponse()->headers->get('Content-Type'));
        $sa->request('GET', '/yonetim/icerik-uretimi?baslangic=2000-01-01&bitis=2000-01-31');
        self::assertSelectorTextContains('body', 'Bu aralıkta üretim yok');
    }

    public function testTeacherTakesAttendanceAndTheStudentSeesIt(): void
    {
        $this->bootPeople();
        $refs = $this->withKernel(function (): array {
            $c = static::getContainer();
            $years = $c->get(\App\Service\AcademicYearManager::class);
            $classrooms = $c->get(\App\Service\ClassroomManager::class);
            $enrollments = $c->get(\App\Service\ClassroomStudentEnrollmentManager::class);
            $teachers = $c->get(\App\Service\ClassroomTeacherAssignmentManager::class);
            $profiles = $c->get(\App\Service\StudentProfileManager::class);
            $hasher = $c->get(InvitationCodeDigestHasher::class);
            $em = $c->get(EntityManagerInterface::class);
            self::assertInstanceOf(\App\Service\AcademicYearManager::class, $years);
            self::assertInstanceOf(\App\Service\ClassroomManager::class, $classrooms);
            self::assertInstanceOf(\App\Service\ClassroomStudentEnrollmentManager::class, $enrollments);
            self::assertInstanceOf(\App\Service\ClassroomTeacherAssignmentManager::class, $teachers);
            self::assertInstanceOf(\App\Service\StudentProfileManager::class, $profiles);
            self::assertInstanceOf(InvitationCodeDigestHasher::class, $hasher);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $owner = $this->user('q-owner@example.com');
            $ada = $this->institution('Ada Koleji');
            $year = $years->createPlanned($ada, $owner, '2026-2027', new \DateTimeImmutable('2026-09-01'), new \DateTimeImmutable('2027-06-30'), 'setup');
            $years->activate($year, $owner, 'setup');
            $classroom = $classrooms->create($year, $owner, '4-A', GradeLevel::Grade4, 'setup', 'A');
            $other = $classrooms->create($year, $owner, '4-B', GradeLevel::Grade4, 'setup', 'B');
            $request = new \App\Dto\StudentProfileRequest();
            $request->gradeLevel = GradeLevel::Grade4;
            $profiles->completeOnboarding($this->user('q-student@example.com'), $request);
            $repo = $em->getRepository(\App\Entity\InstitutionMembership::class);
            $student = $repo->findOneBy(['user' => $this->user('q-student@example.com'), 'institution' => $ada]);
            $teacher = $repo->findOneBy(['user' => $this->user('q-teacher@example.com'), 'institution' => $ada]);
            self::assertInstanceOf(\App\Entity\InstitutionMembership::class, $student);
            self::assertInstanceOf(\App\Entity\InstitutionMembership::class, $teacher);
            $enrollment = $enrollments->enroll($classroom, $owner, $student, 'setup');
            $teachers->assign($classroom, $owner, $teacher, \App\Enum\TeacherAssignmentRole::cases()[0], 'setup');
            \App\Tests\Support\SchoolListFixtures::completeTeacher($em, $this->user('q-teacher@example.com'));
            \App\Tests\Support\SchoolListFixtures::assignStudentSchool($em, $this->user('q-student@example.com'));

            return [
                'classroom' => $hasher->workspaceReference('classroom', $classroom->getId()),
                'other' => $hasher->workspaceReference('classroom', $other->getId()),
                'enrollment' => $hasher->workspaceReference('student_enrollment', $enrollment->getId()),
            ];
        });
        $today = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Istanbul')))->format('Y-m-d');
        $yesterday = (new \DateTimeImmutable('yesterday', new \DateTimeZone('Europe/Istanbul')))->format('Y-m-d');

        $teacher = $this->browser();
        $this->login($teacher, 'q-teacher@example.com');
        $teacher->request('GET', '/ogretmen/siniflar/'.$refs['other'].'/yoklama');
        self::assertResponseStatusCodeSame(404);
        $crawler = $teacher->request('GET', '/ogretmen/siniflar/'.$refs['classroom'].'/yoklama?tarih=2099-01-01');
        self::assertResponseIsSuccessful();
        self::assertSame($today, $crawler->filter('input[name="day"]')->attr('value'), 'A future day falls back to today.');
        $teacher->submit($crawler->filter('[data-testid="attendance-form"]')->form(['status['.$refs['enrollment'].']' => 'absent']));
        self::assertResponseRedirects();
        $crawler = $teacher->request('GET', '/ogretmen/siniflar/'.$refs['classroom'].'/yoklama?tarih='.$yesterday);
        $teacher->submit($crawler->filter('[data-testid="attendance-form"]')->form(['status['.$refs['enrollment'].']' => 'late']));
        // Correcting today's record keeps one row per day.
        $crawler = $teacher->request('GET', '/ogretmen/siniflar/'.$refs['classroom'].'/yoklama?tarih='.$today);
        self::assertSame('absent', $crawler->filter('input[name="status['.$refs['enrollment'].']"]:checked')->attr('value'));
        self::assertSame(2, $this->countTable('attendance_records'));

        $owner = $this->browser();
        $this->login($owner, 'q-owner@example.com');
        $crawler = $owner->request('GET', '/kurum/siniflar/'.$refs['classroom'].'/yoklama?tarih='.$yesterday);
        self::assertResponseIsSuccessful();
        self::assertSame('late', $crawler->filter('input[name="status['.$refs['enrollment'].']"]:checked')->attr('value'));

        $student = $this->browser();
        $this->login($student, 'q-student@example.com');
        $student->request('GET', '/ogrenci/devamsizligim');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="attendance-summary"]', '1 gün gelmedin');
        self::assertSelectorTextContains('[data-testid="attendance-summary"]', '1 kez geç kaldın');
        $student->request('GET', '/ogretmen/siniflar/'.$refs['classroom'].'/yoklama');
        self::assertResponseStatusCodeSame(404);
    }

    public function testTeacherAndLeadershipWriteNotesTheStudentReads(): void
    {
        $this->bootPeople();
        $refs = $this->withKernel(function (): array {
            $c = static::getContainer();
            $years = $c->get(\App\Service\AcademicYearManager::class);
            $classrooms = $c->get(\App\Service\ClassroomManager::class);
            $enrollments = $c->get(\App\Service\ClassroomStudentEnrollmentManager::class);
            $teachers = $c->get(\App\Service\ClassroomTeacherAssignmentManager::class);
            $profiles = $c->get(\App\Service\StudentProfileManager::class);
            $hasher = $c->get(InvitationCodeDigestHasher::class);
            $em = $c->get(EntityManagerInterface::class);
            self::assertInstanceOf(\App\Service\AcademicYearManager::class, $years);
            self::assertInstanceOf(\App\Service\ClassroomManager::class, $classrooms);
            self::assertInstanceOf(\App\Service\ClassroomStudentEnrollmentManager::class, $enrollments);
            self::assertInstanceOf(\App\Service\ClassroomTeacherAssignmentManager::class, $teachers);
            self::assertInstanceOf(\App\Service\StudentProfileManager::class, $profiles);
            self::assertInstanceOf(InvitationCodeDigestHasher::class, $hasher);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $owner = $this->user('q-owner@example.com');
            $ada = $this->institution('Ada Koleji');
            $year = $years->createPlanned($ada, $owner, '2026-2027', new \DateTimeImmutable('2026-09-01'), new \DateTimeImmutable('2027-06-30'), 'setup');
            $years->activate($year, $owner, 'setup');
            $classroom = $classrooms->create($year, $owner, '3-A', GradeLevel::Grade3, 'setup', 'A');
            $other = $classrooms->create($year, $owner, '3-B', GradeLevel::Grade3, 'setup', 'B');
            $request = new \App\Dto\StudentProfileRequest();
            $request->gradeLevel = GradeLevel::Grade3;
            $profiles->completeOnboarding($this->user('q-student@example.com'), $request);
            $repo = $em->getRepository(\App\Entity\InstitutionMembership::class);
            $studentMembership = $repo->findOneBy(['user' => $this->user('q-student@example.com'), 'institution' => $ada]);
            $teacherMembership = $repo->findOneBy(['user' => $this->user('q-teacher@example.com'), 'institution' => $ada]);
            self::assertInstanceOf(\App\Entity\InstitutionMembership::class, $studentMembership);
            self::assertInstanceOf(\App\Entity\InstitutionMembership::class, $teacherMembership);
            $enrollment = $enrollments->enroll($classroom, $owner, $studentMembership, 'setup');
            $teachers->assign($classroom, $owner, $teacherMembership, \App\Enum\TeacherAssignmentRole::cases()[0], 'setup');
            \App\Tests\Support\SchoolListFixtures::completeTeacher($em, $this->user('q-teacher@example.com'));
            \App\Tests\Support\SchoolListFixtures::assignStudentSchool($em, $this->user('q-student@example.com'));

            return [
                'classroom' => $hasher->workspaceReference('classroom', $classroom->getId()),
                'other' => $hasher->workspaceReference('classroom', $other->getId()),
                'enrollment' => $hasher->workspaceReference('student_enrollment', $enrollment->getId()),
            ];
        });

        $teacher = $this->browser();
        $this->login($teacher, 'q-teacher@example.com');
        $teacher->request('GET', '/ogretmen/siniflar/'.$refs['other'].'/notlar');
        self::assertResponseStatusCodeSame(404);
        $crawler = $teacher->request('GET', '/ogretmen/siniflar/'.$refs['classroom'].'/notlar');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="student-notes-empty"]');
        $teacher->submit($crawler->filter('[data-testid="student-note-form"]')->form(['student' => $refs['enrollment'], 'body' => 'Carpim tablosunda cok iyisin']));
        self::assertResponseRedirects();
        $teacher->followRedirect();
        self::assertSelectorTextContains('[data-testid="student-notes"]', 'Carpim tablosunda cok iyisin');
        $teacher->request('POST', '/ogretmen/siniflar/'.$refs['classroom'].'/notlar', ['_token' => $this->csrf($teacher, 'student_note_write'), 'student' => str_repeat('a', 20), 'body' => 'Baska']);
        $teacher->followRedirect();
        self::assertStringContainsString('Öğrenci bu sınıfta değil.', (string) $teacher->getResponse()->getContent());

        $owner = $this->browser();
        $this->login($owner, 'q-owner@example.com');
        $crawler = $owner->request('GET', '/kurum/siniflar/'.$refs['classroom'].'/notlar');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="student-notes"]', 'Carpim tablosunda cok iyisin');
        $owner->submit($crawler->filter('[data-testid="student-note-form"]')->form(['student' => $refs['enrollment'], 'body' => 'Veli toplantisinda gorusuruz']));
        self::assertResponseRedirects();

        $student = $this->browser();
        $this->login($student, 'q-student@example.com');
        $student->request('GET', '/ogrenci/ogretmen-notlari');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="student-notes"]', 'Carpim tablosunda cok iyisin');
        self::assertSelectorTextContains('[data-testid="student-notes"]', 'Veli toplantisinda gorusuruz');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM student_notes WHERE read_at IS NULL'));
        $student->request('GET', '/ogretmen/siniflar/'.$refs['classroom'].'/notlar');
        self::assertResponseStatusCodeSame(404);
        self::assertSame(2, $this->auditCount('student_note_written'));
        self::assertSame(2, (int) $this->scalar("SELECT COUNT(*) FROM user_notifications n JOIN users u ON u.id = n.recipient_id WHERE n.type = 'teacher_note_written' AND u.email = 'q-student@example.com'"));
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM user_notifications WHERE body LIKE '%Carpim%'"));
    }

    public function testOwnerCreatesAndDifferentManagerPublishes(): void
    {
        $this->bootPeople();
        $refs = $this->seedCurriculum();
        $owner = $this->browser();
        $this->login($owner, 'q-owner@example.com');
        $before = $this->countTable('questions');
        $created = $this->auditCount('question_created');
        $published = $this->auditCount('question_published');
        $crawler = $owner->request('GET', '/kurum/sorular/yeni?ders='.$refs['subject'].'&sinif=1');
        self::assertResponseIsSuccessful();
        self::assertSame($before, $this->countTable('questions'));
        $page = (string) $owner->getResponse()->getContent();
        self::assertStringContainsString('Toplama kazanimi', $page);
        self::assertStringNotContainsString('Taslak kazanimi', $page);
        $values = $crawler->selectButton('Taslağı oluştur')->form()->getPhpValues();
        $owner->request('POST', '/kurum/sorular/yeni', array_merge($values, [
            'stem' => 'Kurum toplama',
            'content_license' => '1',
            'option_1' => 'Bir',
            'option_2' => 'Iki',
            'correct' => '2',
            'outcome_ref' => $refs['outcome'],
            'institution_id' => $this->institutionId('Bora Koleji'),
        ]));
        self::assertResponseRedirects();
        $location = (string) $owner->getResponse()->headers->get('Location');
        self::assertSame($before + 1, $this->countTable('questions'));
        self::assertSame($created + 1, $this->auditCount('question_created'));
        self::assertSame('institution', $this->questionColumn('scope'));
        self::assertSame('Ada Koleji', $this->questionInstitution());
        $owner->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Doğru seçenek', (string) $owner->getResponse()->getContent());
        $owner->submit($owner->getCrawler()->selectButton('İncelemeye gönder')->form());
        self::assertResponseRedirects();
        $owner->request('POST', $location.'/yayinla', ['_token' => $this->csrf($owner, 'institution_question_publish')]);
        self::assertResponseRedirects();
        self::assertSame('in_review', $this->questionColumn('status'));
        self::assertSame($published, $this->auditCount('question_published'));

        $manager = $this->browser();
        $this->login($manager, 'q-manager@example.com');
        $manager->request('GET', $location);
        self::assertStringContainsString('Doğru seçenek', (string) $manager->getResponse()->getContent());
        $manager->submit($manager->getCrawler()->selectButton('Yayınla')->form());
        self::assertResponseRedirects();
        self::assertSame('published', $this->questionColumn('status'));
        self::assertSame($published + 1, $this->auditCount('question_published'));

        $picker = $this->browser();
        $this->login($picker, 'q-owner@example.com');
        $picker->request('GET', '/kurum/testler/yeni?sinif=1');
        $list = (string) $picker->getResponse()->getContent();
        self::assertStringContainsString('Kurum toplama', $list);
        self::assertStringNotContainsString('correctStableKey', $list);
        self::assertStringNotContainsString('q-owner@example.com', $list);
        self::assertStringNotContainsString($this->adaQuestionId(), $list);
    }

    public function testQuestionBankListsOnlyThisInstitutionsQuestions(): void
    {
        $this->bootPeople();
        $refs = $this->seedCurriculum();
        $this->seedForeignQuestion($refs['outcome_id']);
        $owner = $this->browser();
        $this->login($owner, 'q-owner@example.com');
        $owner->request('GET', '/kurum/soru-bankasi');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="iqb-empty"]');
        self::assertSelectorTextContains('.panel-sidebar, nav', 'Soru bankası');

        $crawler = $owner->request('GET', '/kurum/sorular/yeni?ders='.$refs['subject'].'&sinif=1');
        $values = $crawler->selectButton('Taslağı oluştur')->form()->getPhpValues();
        $owner->request('POST', '/kurum/sorular/yeni', array_merge($values, [
            'stem' => 'Kurum toplama',
            'content_license' => '1',
            'option_1' => 'Bir',
            'option_2' => 'Iki',
            'correct' => '2',
            'outcome_ref' => $refs['outcome'],
        ]));
        self::assertResponseRedirects();

        $owner->request('GET', '/kurum/soru-bankasi');
        $page = (string) $owner->getResponse()->getContent();
        self::assertSelectorExists('[data-testid="iqb-list"]');
        self::assertStringContainsString('Kurum toplama', $page);
        self::assertStringNotContainsString('Yabanci soru', $page);
        self::assertStringNotContainsString('Platform sorusu', $page);
        self::assertStringNotContainsString('correctStableKey', $page);

        $owner->request('GET', '/kurum/soru-bankasi?durum=published');
        self::assertSelectorExists('[data-testid="iqb-empty"]');
        $owner->request('GET', '/kurum/soru-bankasi?durum=draft&q=toplama&sinif=1');
        self::assertStringContainsString('Kurum toplama', (string) $owner->getResponse()->getContent());
        $owner->request('GET', '/kurum/soru-bankasi?q=yokboyle');
        self::assertSelectorTextContains('[data-testid="iqb-empty"]', 'Süzgeçleri temizle');

        $bora = $this->browser();
        $this->login($bora, 'q-bora@example.com');
        $bora->request('GET', '/kurum/soru-bankasi');
        $other = (string) $bora->getResponse()->getContent();
        self::assertStringNotContainsString('Kurum toplama', $other);
    }

    public function testTeacherOpensPersonalWorkspaceAndPublishesOwnQuestionForOwnClasses(): void
    {
        $this->bootPeople();
        $refs = $this->seedCurriculum();
        $this->withKernel(function (): void {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            \App\Tests\Support\SchoolListFixtures::completeTeacher($em, $this->user('q-global-teacher@example.com'));
        });
        $teacher = $this->browser();
        $this->login($teacher, 'q-global-teacher@example.com');
        $crawler = $teacher->request('GET', '/ogretmen/kisisel-siniflarim');
        self::assertResponseIsSuccessful();
        $teacher->submit($crawler->filter('[data-testid="personal-workspace-open"]')->form());
        self::assertResponseRedirects('/kurum/siniflar');
        $again = $this->csrf($teacher, 'teacher_personal_workspace_open');
        $teacher->request('POST', '/ogretmen/kisisel-siniflarim', ['_token' => $again]);
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM institutions WHERE type = 'personal_teacher'"));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM academic_years y INNER JOIN institutions i ON i.id = y.institution_id WHERE i.type = 'personal_teacher' AND y.status = 'active'"));

        $teacher = $this->browser();
        $this->login($teacher, 'q-global-teacher@example.com');
        $teacher->request('GET', '/ogretmen/soru-bankasi');
        if ($teacher->getResponse()->isRedirect()) {
            self::assertResponseRedirects('/kurum/soru-bankasi');
        } else {
            self::assertSelectorExists('[data-testid="teacher-bank-personal"]');
        }
        $teacher->request('GET', '/ogretmen/soru-bankasi/kisisel');
        self::assertResponseRedirects('/kurum/soru-bankasi');
        $crawler = $teacher->request('GET', '/kurum/sorular/yeni?ders='.$refs['subject'].'&sinif=1');
        $values = $crawler->selectButton('Taslağı oluştur')->form()->getPhpValues();
        $teacher->request('POST', '/kurum/sorular/yeni', array_merge($values, [
            'stem' => 'Ogretmenin kendi sorusu',
            'content_license' => '1',
            'option_1' => 'Bir',
            'option_2' => 'Iki',
            'correct' => '1',
            'outcome_ref' => $refs['outcome'],
        ]));
        self::assertResponseRedirects();
        $teacher->followRedirect();
        $teacher->submit($teacher->getCrawler()->selectButton('İncelemeye gönder')->form());
        $teacher->followRedirect();
        $teacher->submit($teacher->getCrawler()->selectButton('Yayınla')->form());
        self::assertResponseRedirects();
        self::assertSame('published', (string) $this->scalar("SELECT q.status FROM questions q INNER JOIN institutions i ON i.id = q.institution_id WHERE i.type = 'personal_teacher'"));

        // Açık uçlu soru: no options, no answer key; the teacher will grade the written answers.
        $crawler = $teacher->request('GET', '/kurum/sorular/yeni?ders='.$refs['subject'].'&sinif=1');
        self::assertSelectorExists('[data-testid="question-type"]');
        $values = $crawler->selectButton('Taslağı oluştur')->form()->getPhpValues();
        $teacher->request('POST', '/kurum/sorular/yeni', array_merge($values, [
            'question_type' => 'open_ended',
            'stem' => 'Fotosentezi kendi cumlelerinle acikla',
            'content_license' => '1',
            'outcome_ref' => $refs['outcome'],
        ]));
        self::assertResponseRedirects();
        $teacher->followRedirect();
        self::assertSelectorExists('[data-testid="question-open-ended"]');
        // Two revisions can share a created_at second, so count instead of taking the "latest" row.
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM question_revisions r INNER JOIN questions q ON q.id = r.question_id INNER JOIN institutions i ON i.id = q.institution_id WHERE i.type = 'personal_teacher' AND r.type = 'short_answer'"));
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM question_revision_options o INNER JOIN question_revisions r ON r.id = o.revision_id WHERE r.type = 'short_answer'"));

        // Classroom cap of the personal workspace.
        $this->withKernel(function (): void {
            $years = static::getContainer()->get(\App\Repository\AcademicYearRepository::class);
            self::assertInstanceOf(\App\Repository\AcademicYearRepository::class, $years);
            $classrooms = static::getContainer()->get(\App\Service\ClassroomManager::class);
            self::assertInstanceOf(\App\Service\ClassroomManager::class, $classrooms);
            $year = $years->findOneBy([]);
            self::assertInstanceOf(\App\Entity\AcademicYear::class, $year);
            $actor = $this->user('q-global-teacher@example.com');
            for ($i = 1; $i <= \App\Service\PersonalWorkspace\PersonalTeacherWorkspace::MAX_CLASSROOMS; ++$i) {
                $classrooms->create($year, $actor, 'Kisisel '.$i, GradeLevel::Grade1, 'panel_create', 'A'.$i);
            }
            try {
                $classrooms->create($year, $actor, 'Fazla sinif', GradeLevel::Grade1, 'panel_create', 'Z');
                self::fail('Sixth classroom must be rejected.');
            } catch (\App\Exception\ClassroomException) {
            }
        });

        // Join code: the teacher shares it, a grade-1 student joins, a rotated code stops working.
        $this->withKernel(function (): void {
            $profiles = static::getContainer()->get(\App\Service\StudentProfileManager::class);
            self::assertInstanceOf(\App\Service\StudentProfileManager::class, $profiles);
            $request = new \App\Dto\StudentProfileRequest();
            $request->gradeLevel = GradeLevel::Grade1;
            $profiles->completeOnboarding($this->user('q-student@example.com'), $request);
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            \App\Tests\Support\SchoolListFixtures::assignStudentSchool($em, $this->user('q-student@example.com'));
        });
        $teacher = $this->browser();
        $this->login($teacher, 'q-global-teacher@example.com');
        $teacher->request('GET', '/ogretmen/kisisel-siniflarim');
        $crawler = $teacher->followRedirect();
        $classLink = $crawler->filter('a[href^="/kurum/siniflar/"]')->reduce(static fn ($a): bool => 1 === preg_match('#/kurum/siniflar/[0-9a-f]{20}$#', (string) $a->attr('href')))->first()->attr('href') ?? '';
        $page = $teacher->request('GET', $classLink);
        $teacher->click($page->filter('[data-testid="classroom-join-code"]')->link());
        self::assertResponseIsSuccessful();
        $code = trim($teacher->getCrawler()->filter('[data-testid="join-code"]')->text());
        self::assertMatchesRegularExpression('/^[A-Z2-9]{3}-[A-Z2-9]{3}$/', $code);

        $student = $this->browser();
        $this->login($student, 'q-student@example.com');
        $form = $student->request('GET', '/ogrenci/sinifa-katil?kod='.$code);
        self::assertSelectorExists('[data-testid="join-preview"]');
        $student->submit($form->selectButton('Sınıfa katıl')->form());
        self::assertResponseRedirects('/ogrenci/testler');
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM classroom_student_enrollments e INNER JOIN institutions i ON i.id = e.institution_id WHERE i.type = 'personal_teacher' AND e.status = 'active'"));

        $form = $student->request('GET', '/ogrenci/sinifa-katil?kod='.$code);
        $student->submit($form->selectButton('Sınıfa katıl')->form());
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-testid="join-error"]', 'Zaten');
        $form = $student->request('GET', '/ogrenci/sinifa-katil?kod=ZZZ-ZZZ');
        $student->submit($form->selectButton('Sınıfa katıl')->form());
        self::assertSelectorTextContains('[data-testid="join-error"]', 'bulunamadı');

        // "Sınıfım için içerik": the teacher publishes a video and a note to own classes, no second publisher.
        $teacher = $this->browser();
        $this->login($teacher, 'q-global-teacher@example.com');
        $crawler = $teacher->request('GET', '/ogretmen/sinif-icerikleri');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('[data-testid="class-post-form"]')->form();
        $teacher->submit($form, ['tur' => 'video', 'baslik' => 'Tahtadaki cozumler', 'video' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'metin' => 'Dersteki ornekler']);
        self::assertResponseRedirects('/ogretmen/sinif-icerikleri');
        $crawler = $teacher->request('GET', '/ogretmen/sinif-icerikleri');
        self::assertSelectorTextContains('[data-testid="class-post-list"]', 'Tahtadaki cozumler');
        $teacher->submit($crawler->filter('[data-testid="class-post-form"]')->form(), ['tur' => 'video', 'baslik' => 'Kotu link', 'video' => 'https://example.com/x', 'metin' => '']);
        $teacher->followRedirect();
        self::assertSelectorTextContains('body', 'YouTube veya Vimeo');
        $crawler = $teacher->request('GET', '/ogretmen/sinif-icerikleri');
        $teacher->submit($crawler->filter('[data-testid="class-post-form"]')->form(), ['tur' => 'note', 'baslik' => 'Ozet not', 'video' => '', 'metin' => "Birinci satir\n<script>x</script>Ikinci satir"]);
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM teacher_class_posts'));
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM teacher_class_posts WHERE body LIKE '%<script>%'"));

        $student = $this->browser();
        $this->login($student, 'q-student@example.com');
        $student->request('GET', '/ogrenci/ogretmeninden');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="student-teacher-posts"]', 'Tahtadaki cozumler');
        self::assertSelectorExists('iframe[src="https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ"]');
        self::assertSelectorTextContains('[data-testid="student-teacher-posts"]', 'Ozet not');

        $crawler = $teacher->request('GET', '/ogretmen/sinif-icerikleri');
        $teacher->submit($crawler->filter('[data-testid="class-post-list"] form')->first()->form());
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM teacher_class_posts WHERE archived_at IS NOT NULL'));
        $other = $this->browser();
        $this->login($other, 'q-owner@example.com');
        $other->request('POST', '/ogretmen/sinif-icerikleri/'.(string) $this->scalar("SELECT LOWER(CONCAT_WS('-', SUBSTR(HEX(id),1,8), SUBSTR(HEX(id),9,4), SUBSTR(HEX(id),13,4), SUBSTR(HEX(id),17,4), SUBSTR(HEX(id),21))) FROM teacher_class_posts WHERE archived_at IS NULL LIMIT 1").'/kaldir', ['_token' => 'x']);
        self::assertContains($other->getResponse()->getStatusCode(), [403, 404], 'Only the author removes a post.');

        $teacher = $this->browser();
        $this->login($teacher, 'q-global-teacher@example.com');
        $codePage = $teacher->request('GET', $classLink.'/katilim-kodu');
        $teacher->submit($codePage->selectButton('Kodu yenile')->form());
        $teacher->followRedirect();
        self::assertNotSame($code, trim($teacher->getCrawler()->filter('[data-testid="join-code"]')->text()));
        self::assertSame(1, $this->auditCount('classroom_join_code_rotated'));
        self::assertSame(1, $this->auditCount('classroom_join_code_used'));

        $student = $this->browser();
        $this->login($student, 'q-student@example.com');
        $crawler = $student->request('GET', '/ogretmen/kisisel-siniflarim');
        self::assertSelectorNotExists('[data-testid="personal-workspace-open"]');
        $student->request('POST', '/ogretmen/kisisel-siniflarim', ['_token' => $this->csrf($student, 'teacher_personal_workspace_open')]);
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM institutions WHERE type = 'personal_teacher'"));
    }

    public function testSuperAdminCopiesAPublishedInstitutionQuestionIntoThePool(): void
    {
        $this->bootPeople();
        $refs = $this->seedCurriculum();
        $owner = $this->browser();
        $this->login($owner, 'q-owner@example.com');
        $crawler = $owner->request('GET', '/kurum/sorular/yeni?ders='.$refs['subject'].'&sinif=1');
        $values = $crawler->selectButton('Taslağı oluştur')->form()->getPhpValues();
        $owner->request('POST', '/kurum/sorular/yeni', array_merge($values, [
            'stem' => 'Havuza aday soru',
            'content_license' => '1',
            'option_1' => 'Bir',
            'option_2' => 'Iki',
            'correct' => '2',
            'outcome_ref' => $refs['outcome'],
        ]));
        $location = (string) $owner->getResponse()->headers->get('Location');
        $owner->followRedirect();
        $owner->submit($owner->getCrawler()->selectButton('İncelemeye gönder')->form());

        $sa = $this->browser();
        $this->login($sa, 'q-sa@example.com');
        $sa->request('GET', '/yonetim/sorular/kurum-sorulari');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="pool-empty"]');

        $manager = $this->browser();
        $this->login($manager, 'q-manager@example.com');
        $manager->request('GET', $location);
        $manager->submit($manager->getCrawler()->selectButton('Yayınla')->form());
        self::assertSame('published', $this->questionColumn('status'));

        $before = $this->countTable('questions');
        $sa = $this->browser();
        $this->login($sa, 'q-sa@example.com');
        $crawler = $sa->request('GET', '/yonetim/sorular/kurum-sorulari');
        self::assertStringContainsString('Havuza aday soru', (string) $sa->getResponse()->getContent());
        $sa->request('POST', (string) $crawler->filter('[data-testid="pool-list"] form')->attr('action'), ['_token' => 'bad']);
        self::assertResponseStatusCodeSame(403);
        $sa->submit($crawler->filter('[data-testid="pool-list"] form')->form());
        self::assertResponseRedirects();
        self::assertSame($before + 1, $this->countTable('questions'));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM questions WHERE scope = 'platform' AND status = 'draft'"));
        self::assertSame(1, $this->auditCount('question_copied_to_pool'));
        self::assertSame('published', $this->questionColumn('status'), 'Source stays published.');

        $sa->request('GET', '/yonetim/sorular/kurum-sorulari');
        self::assertSelectorExists('[data-testid="pool-copied"]');

        // "Zaten var": the platform copy now has the same text and options, so the pool already has it.
        $this->withKernel(static function (): void {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $copier = static::getContainer()->get(\App\Question\Pool\QuestionPoolCopier::class);
            self::assertInstanceOf(\App\Question\Pool\QuestionPoolCopier::class, $copier);
            $source = $em->getRepository(Question::class)->findOneBy(['scope' => QuestionScope::Institution]);
            self::assertInstanceOf(Question::class, $source);
            $revision = $em->getRepository(QuestionRevision::class)->findOneBy(['question' => $source]);
            self::assertInstanceOf(QuestionRevision::class, $revision);
            $options = array_map(
                static fn (\App\Entity\QuestionRevisionOption $o): array => $o->getContent(),
                $em->getRepository(\App\Entity\QuestionRevisionOption::class)->findBy(['revision' => $revision]),
            );
            self::assertTrue($copier->existsInPool($source, $revision->getStemContent(), $options));
            self::assertFalse($copier->existsInPool($source, QuestionContentDocument::paragraph('Bambaska bir soru')->toArray(), $options));
        });

        $head = $this->browser();
        $this->login($head, 'q-head@example.com');
        $head->request('GET', '/yonetim/sorular/kurum-sorulari');
        self::assertResponseStatusCodeSame(403);
    }

    public function testSuperAdminCopiesAnImageQuestionWithItsOwnPlatformImage(): void
    {
        if (!\function_exists('imagepng')) {
            self::markTestSkipped('GD PNG support is required.');
        }
        $this->bootPeople();
        $refs = $this->seedCurriculum();
        $owner = $this->browser();
        $this->login($owner, 'q-owner@example.com');
        $owner->request('GET', '/kurum/sorular/yeni?ders='.$refs['subject'].'&sinif=1');
        $path = tempnam(sys_get_temp_dir(), 'qimg');
        self::assertIsString($path);
        file_put_contents($path, $this->pngBytes());
        $owner->request('POST', '/kurum/sorular/yeni', $this->validCreatePayload($owner, $refs), [
            'question_image' => new UploadedFile($path, 'soru.png', 'image/png', null, true),
        ]);
        self::assertResponseRedirects();
        $location = (string) $owner->getResponse()->headers->get('Location');

        // The scan worker is not part of this test: mark the institution image ready and clean.
        $this->withKernel(static function (): void {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $asset = $em->createQuery('SELECT a FROM '.StoredMediaAsset::class.' a')->getOneOrNullResult();
            self::assertInstanceOf(StoredMediaAsset::class, $asset);
            $now = new \DateTimeImmutable();
            $asset->markScanStatus(StoredMediaScanStatus::Clean, $now);
            $asset->markReady($now);
            $em->flush();
        });
        $owner->request('GET', $location);
        $owner->submit($owner->getCrawler()->selectButton('İncelemeye gönder')->form());
        $manager = $this->browser();
        $this->login($manager, 'q-manager@example.com');
        $manager->request('GET', $location);
        $manager->submit($manager->getCrawler()->selectButton('Yayınla')->form());
        self::assertSame('published', $this->questionColumn('status'));
        $sourceAsset = (string) $this->scalar("SELECT LOWER(HEX(id)) FROM stored_media_assets WHERE scope = 'institution'");

        $sa = $this->browser();
        $this->login($sa, 'q-sa@example.com');
        $crawler = $sa->request('GET', '/yonetim/sorular/kurum-sorulari');
        $sa->submit($crawler->filter('[data-testid="pool-list"] form')->form());
        self::assertResponseRedirects();
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM questions WHERE scope = 'platform' AND status = 'draft'"));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM stored_media_assets WHERE scope = 'institution'"));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM stored_media_assets WHERE scope = 'platform' AND institution_id IS NULL"));
        $copyAsset = (string) $this->scalar("SELECT LOWER(HEX(id)) FROM stored_media_assets WHERE scope = 'platform'");
        self::assertNotSame($sourceAsset, $copyAsset);
        $copyStem = (string) $this->scalar("SELECT CAST(r.stem_content AS CHAR) FROM question_revisions r JOIN questions q ON q.id = r.question_id WHERE q.scope = 'platform'");
        $sourceStem = (string) $this->scalar("SELECT CAST(r.stem_content AS CHAR) FROM question_revisions r JOIN questions q ON q.id = r.question_id WHERE q.scope = 'institution'");
        $hyphen = static fn (string $hex): string => substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);
        self::assertStringContainsString($hyphen($copyAsset), $copyStem);
        self::assertStringNotContainsString($hyphen($sourceAsset), $copyStem);
        self::assertStringContainsString($hyphen($sourceAsset), $sourceStem);
    }

    public function testClosedPersonalWorkspaceCanBeReopenedThenIsPurgedAfterNinetyDays(): void
    {
        $this->bootPeople();
        $refs = $this->seedCurriculum();
        $this->withKernel(function (): void {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            \App\Tests\Support\SchoolListFixtures::completeTeacher($em, $this->user('q-global-teacher@example.com'));
        });
        $teacher = $this->browser();
        $this->login($teacher, 'q-global-teacher@example.com');
        $crawler = $teacher->request('GET', '/ogretmen/kisisel-siniflarim');
        $teacher->submit($crawler->filter('[data-testid="personal-workspace-open"]')->form());
        $crawler = $teacher->followRedirect();
        self::assertSelectorExists('[data-testid="personal-workspace-settings"]');
        $crawler = $teacher->request('GET', '/kurum/sorular/yeni?ders='.$refs['subject'].'&sinif=1');
        $values = $crawler->selectButton('Taslağı oluştur')->form()->getPhpValues();
        $teacher->request('POST', '/kurum/sorular/yeni', array_merge($values, [
            'stem' => 'Silinecek kisisel soru',
            'content_license' => '1',
            'option_1' => 'Bir',
            'option_2' => 'Iki',
            'correct' => '1',
            'outcome_ref' => $refs['outcome'],
        ]));
        self::assertResponseRedirects();
        self::assertSame(1, $this->countTable('questions'));

        // Without the confirmation box nothing changes.
        $teacher->request('GET', '/ogretmen/kisisel-siniflarim/ayarlar');
        $teacher->request('POST', '/ogretmen/kisisel-siniflarim/kapat', ['_token' => $this->csrf($teacher, 'teacher_personal_workspace_close')]);
        self::assertResponseRedirects('/ogretmen/kisisel-siniflarim/ayarlar');
        self::assertSame('active', (string) $this->scalar("SELECT status FROM institutions WHERE type = 'personal_teacher'"));

        $crawler = $teacher->request('GET', '/ogretmen/kisisel-siniflarim/ayarlar');
        $teacher->submit($crawler->filter('form.tpw-close-form')->form(['confirm' => '1']));
        self::assertResponseRedirects('/ogretmen/kisisel-siniflarim');
        $teacher->followRedirect();
        self::assertSelectorExists('[data-testid="personal-workspace-closed"]');
        self::assertSame('suspended', (string) $this->scalar("SELECT status FROM institutions WHERE type = 'personal_teacher'"));
        $teacher->request('GET', '/kurum/soru-bankasi');
        self::assertResponseStatusCodeSame(403);
        $teacher->request('GET', '/ogretmen/soru-bankasi/kisisel');
        self::assertResponseRedirects('/ogretmen/kisisel-siniflarim');

        // Reopen within the period, then close again.
        $teacher->request('GET', '/ogretmen/kisisel-siniflarim');
        $teacher->submit($teacher->getCrawler()->filter('[data-testid="personal-workspace-reopen"]')->form());
        self::assertSame('active', (string) $this->scalar("SELECT status FROM institutions WHERE type = 'personal_teacher'"));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM institutions WHERE closure_purge_after IS NOT NULL'));
        $crawler = $teacher->request('GET', '/ogretmen/kisisel-siniflarim/ayarlar');
        $teacher->submit($crawler->filter('form.tpw-close-form')->form(['confirm' => '1']));
        self::assertSame('suspended', (string) $this->scalar("SELECT status FROM institutions WHERE type = 'personal_teacher'"));

        // Not due yet: the command lists nothing and deletes nothing.
        $this->withKernel(static function (): void {
            $purger = static::getContainer()->get(\App\Service\PersonalWorkspace\PersonalWorkspacePurger::class);
            self::assertInstanceOf(\App\Service\PersonalWorkspace\PersonalWorkspacePurger::class, $purger);
            self::assertSame([], $purger->due());
        });
        self::assertSame(1, $this->countTable('questions'));

        // 90 days later.
        $this->withKernel(static function (): void {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $em->getConnection()->executeStatement("UPDATE institutions SET closure_purge_after = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE type = 'personal_teacher'");
        });
        $this->withKernel(static function (): void {
            $kernel = static::$kernel;
            self::assertNotNull($kernel);
            $tester = new \Symfony\Component\Console\Tester\CommandTester((new \Symfony\Bundle\FrameworkBundle\Console\Application($kernel))->find('app:personal-workspace:purge'));
            $tester->execute([]);
            self::assertStringContainsString('1 workspaces are due', $tester->getDisplay());
        });
        self::assertSame(1, $this->countTable('questions'), 'Dry run deletes nothing.');
        $this->withKernel(static function (): void {
            $kernel = static::$kernel;
            self::assertNotNull($kernel);
            $tester = new \Symfony\Component\Console\Tester\CommandTester((new \Symfony\Bundle\FrameworkBundle\Console\Application($kernel))->find('app:personal-workspace:purge'));
            $tester->execute(['--apply' => true]);
            self::assertStringContainsString('questions=1 kept=0', $tester->getDisplay());
        });
        self::assertSame(0, $this->countTable('questions'));
        self::assertSame('archived', (string) $this->scalar("SELECT status FROM institutions WHERE type = 'personal_teacher'"));
        self::assertSame(1, $this->auditCount('personal_workspace_purged'));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM institutions WHERE name = 'Ada Koleji' AND status = 'active'"), 'Other institutions are untouched.');

        $teacher = $this->browser();
        $this->login($teacher, 'q-global-teacher@example.com');
        $teacher->request('POST', '/ogretmen/kisisel-siniflarim/yeniden-ac', ['_token' => $this->csrf($teacher, 'teacher_personal_workspace_reopen')]);
        self::assertSame('archived', (string) $this->scalar("SELECT status FROM institutions WHERE type = 'personal_teacher'"));
    }

    public function testPromotionKeepsRepeatingAndLeavingStudentsApart(): void
    {
        $this->bootPeople();
        $this->withKernel(function (): void {
            $c = static::getContainer();
            $years = $c->get(\App\Service\AcademicYearManager::class);
            $classrooms = $c->get(\App\Service\ClassroomManager::class);
            $enrollments = $c->get(\App\Service\ClassroomStudentEnrollmentManager::class);
            $profiles = $c->get(\App\Service\StudentProfileManager::class);
            $em = $c->get(EntityManagerInterface::class);
            self::assertInstanceOf(\App\Service\AcademicYearManager::class, $years);
            self::assertInstanceOf(\App\Service\ClassroomManager::class, $classrooms);
            self::assertInstanceOf(\App\Service\ClassroomStudentEnrollmentManager::class, $enrollments);
            self::assertInstanceOf(\App\Service\StudentProfileManager::class, $profiles);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $owner = $this->user('q-owner@example.com');
            $ada = $this->institution('Ada Koleji');
            $current = $years->createPlanned($ada, $owner, '2026-2027', new \DateTimeImmutable('2026-09-01'), new \DateTimeImmutable('2027-06-30'), 'setup');
            $years->activate($current, $owner, 'setup');
            $years->createPlanned($ada, $owner, '2027-2028', new \DateTimeImmutable('2027-09-01'), new \DateTimeImmutable('2028-06-30'), 'setup');
            $fifth = $classrooms->create($current, $owner, '5-A', GradeLevel::Grade5, 'setup', 'A');
            $classrooms->create($current, $owner, '12-B', GradeLevel::Grade12, 'setup', 'B');
            $request = new \App\Dto\StudentProfileRequest();
            $request->gradeLevel = GradeLevel::Grade5;
            $profiles->completeOnboarding($this->user('q-student@example.com'), $request);
            $membership = $em->getRepository(\App\Entity\InstitutionMembership::class)->findOneBy(['user' => $this->user('q-student@example.com'), 'institution' => $ada]);
            self::assertInstanceOf(\App\Entity\InstitutionMembership::class, $membership);
            $enrollments->enroll($fifth, $owner, $membership, 'setup');
        });

        $owner = $this->browser();
        $this->login($owner, 'q-owner@example.com');
        $crawler = $owner->request('GET', '/kurum/akademik-yillar/gecis');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="promotion-students"]');
        $select = $crawler->filter('select[name^="exceptions["]')->first();
        $name = (string) $select->attr('name');
        $form = $crawler->filter('[data-testid="promotion-form"]')->form();
        $values = $form->getPhpValues();
        $values['confirm'] = '1';
        $values['exceptions'] = [substr($name, 11, 20) => 'tekrar', str_repeat('f', 20) => 'tekrar', 'bad' => 'ayrildi'];
        $owner->request('POST', '/kurum/akademik-yillar/gecis', $values);
        self::assertResponseRedirects('/kurum/akademik-yillar');
        $owner->followRedirect();
        self::assertStringContainsString('1 öğrenci sınıf tekrarı ile aynı sınıf düzeyinde kaydedildi.', (string) $owner->getResponse()->getContent());
        // The repeating student sits in a new-year 5-A, not 6-A, and keeps grade 5.
        self::assertSame('5-A', (string) $this->scalar("SELECT c.name FROM classrooms c JOIN academic_years y ON y.id = c.academic_year_id WHERE y.name = '2027-2028'"));
        self::assertSame(5, (int) $this->scalar("SELECT c.grade_level FROM classrooms c JOIN academic_years y ON y.id = c.academic_year_id WHERE y.name = '2027-2028'"));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM classroom_student_enrollments e JOIN academic_years y ON y.id = e.academic_year_id WHERE y.name = '2027-2028' AND e.status = 'active'"));
        self::assertSame(5, (int) $this->scalar("SELECT p.grade_level FROM student_profiles p JOIN users u ON u.id = p.user_id WHERE u.normalized_email = 'q-student@example.com'"));
        self::assertSame(1, (int) $this->scalar("SELECT JSON_EXTRACT(metadata, '$.repeated_students') FROM security_audit_events WHERE action = 'year_end_promotion_applied'"));
    }

    public function testPromotionCanLeaveAStudentOut(): void
    {
        $this->bootPeople();
        $this->withKernel(function (): void {
            $c = static::getContainer();
            $years = $c->get(\App\Service\AcademicYearManager::class);
            $classrooms = $c->get(\App\Service\ClassroomManager::class);
            $enrollments = $c->get(\App\Service\ClassroomStudentEnrollmentManager::class);
            $profiles = $c->get(\App\Service\StudentProfileManager::class);
            $em = $c->get(EntityManagerInterface::class);
            self::assertInstanceOf(\App\Service\AcademicYearManager::class, $years);
            self::assertInstanceOf(\App\Service\ClassroomManager::class, $classrooms);
            self::assertInstanceOf(\App\Service\ClassroomStudentEnrollmentManager::class, $enrollments);
            self::assertInstanceOf(\App\Service\StudentProfileManager::class, $profiles);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $owner = $this->user('q-owner@example.com');
            $ada = $this->institution('Ada Koleji');
            $current = $years->createPlanned($ada, $owner, '2026-2027', new \DateTimeImmutable('2026-09-01'), new \DateTimeImmutable('2027-06-30'), 'setup');
            $years->activate($current, $owner, 'setup');
            $years->createPlanned($ada, $owner, '2027-2028', new \DateTimeImmutable('2027-09-01'), new \DateTimeImmutable('2028-06-30'), 'setup');
            $fifth = $classrooms->create($current, $owner, '5-A', GradeLevel::Grade5, 'setup', 'A');
            $classrooms->create($current, $owner, '12-B', GradeLevel::Grade12, 'setup', 'B');
            $request = new \App\Dto\StudentProfileRequest();
            $request->gradeLevel = GradeLevel::Grade5;
            $profiles->completeOnboarding($this->user('q-student@example.com'), $request);
            $membership = $em->getRepository(\App\Entity\InstitutionMembership::class)->findOneBy(['user' => $this->user('q-student@example.com'), 'institution' => $ada]);
            self::assertInstanceOf(\App\Entity\InstitutionMembership::class, $membership);
            $enrollments->enroll($fifth, $owner, $membership, 'setup');
        });

        $owner = $this->browser();
        $this->login($owner, 'q-owner@example.com');
        $crawler = $owner->request('GET', '/kurum/akademik-yillar/gecis');
        $name = (string) $crawler->filter('select[name^="exceptions["]')->first()->attr('name');
        $values = $crawler->filter('[data-testid="promotion-form"]')->form()->getPhpValues();
        $values['confirm'] = '1';
        $values['exceptions'] = [substr($name, 11, 20) => 'ayrildi'];
        $owner->request('POST', '/kurum/akademik-yillar/gecis', $values);
        $owner->followRedirect();
        self::assertStringContainsString('1 öğrenci yeni döneme taşınmadı.', (string) $owner->getResponse()->getContent());
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM classroom_student_enrollments e JOIN academic_years y ON y.id = e.academic_year_id WHERE y.name = '2027-2028'"));
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM classrooms c JOIN academic_years y ON y.id = c.academic_year_id WHERE y.name = '2027-2028'"), 'No empty class is opened for a class whose only student left.');
        self::assertSame(5, (int) $this->scalar("SELECT p.grade_level FROM student_profiles p JOIN users u ON u.id = p.user_id WHERE u.normalized_email = 'q-student@example.com'"));
    }

    public function testLeadershipPromotesClassesIntoThePlannedNextYear(): void
    {
        $this->bootPeople();
        $this->withKernel(function (): void {
            $c = static::getContainer();
            $years = $c->get(\App\Service\AcademicYearManager::class);
            $classrooms = $c->get(\App\Service\ClassroomManager::class);
            $enrollments = $c->get(\App\Service\ClassroomStudentEnrollmentManager::class);
            $profiles = $c->get(\App\Service\StudentProfileManager::class);
            $em = $c->get(EntityManagerInterface::class);
            self::assertInstanceOf(\App\Service\AcademicYearManager::class, $years);
            self::assertInstanceOf(\App\Service\ClassroomManager::class, $classrooms);
            self::assertInstanceOf(\App\Service\ClassroomStudentEnrollmentManager::class, $enrollments);
            self::assertInstanceOf(\App\Service\StudentProfileManager::class, $profiles);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $owner = $this->user('q-owner@example.com');
            $ada = $this->institution('Ada Koleji');
            $current = $years->createPlanned($ada, $owner, '2026-2027', new \DateTimeImmutable('2026-09-01'), new \DateTimeImmutable('2027-06-30'), 'setup');
            $years->activate($current, $owner, 'setup');
            $years->createPlanned($ada, $owner, '2027-2028', new \DateTimeImmutable('2027-09-01'), new \DateTimeImmutable('2028-06-30'), 'setup');
            $fifth = $classrooms->create($current, $owner, '5-A', GradeLevel::Grade5, 'setup', 'A');
            $classrooms->create($current, $owner, '12-B', GradeLevel::Grade12, 'setup', 'B');
            $request = new \App\Dto\StudentProfileRequest();
            $request->gradeLevel = GradeLevel::Grade5;
            $profiles->completeOnboarding($this->user('q-student@example.com'), $request);
            $membership = $em->getRepository(\App\Entity\InstitutionMembership::class)->findOneBy(['user' => $this->user('q-student@example.com'), 'institution' => $ada]);
            self::assertInstanceOf(\App\Entity\InstitutionMembership::class, $membership);
            $enrollments->enroll($fifth, $owner, $membership, 'setup');
        });

        $teacher = $this->browser();
        $this->login($teacher, 'q-teacher@example.com');
        $teacher->request('GET', '/kurum/akademik-yillar/gecis');
        self::assertResponseStatusCodeSame(403);

        $owner = $this->browser();
        $this->login($owner, 'q-owner@example.com');
        $owner->request('GET', '/kurum/akademik-yillar');
        self::assertSelectorExists('[data-testid="year-promotion-link"]');
        $crawler = $owner->request('GET', '/kurum/akademik-yillar/gecis');
        self::assertResponseIsSuccessful();
        $page = (string) $owner->getResponse()->getContent();
        self::assertStringContainsString('6-A (6. sınıf)', $page);
        self::assertStringContainsString('Mezun', $page);

        $form = $crawler->filter('[data-testid="promotion-form"]')->form();
        $values = $form->getPhpValues();
        unset($values['confirm']);
        $owner->request('POST', '/kurum/akademik-yillar/gecis', $values);
        self::assertResponseRedirects();
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM classrooms c JOIN academic_years y ON y.id = c.academic_year_id WHERE y.name = '2027-2028'"));

        $owner->submit($form, ['confirm' => '1']);
        self::assertResponseRedirects('/kurum/akademik-yillar');
        $owner->followRedirect();
        self::assertStringContainsString('1 yeni sınıf açıldı, 1 öğrenci yeni döneme taşındı.', (string) $owner->getResponse()->getContent());
        self::assertSame('6-A', (string) $this->scalar("SELECT c.name FROM classrooms c JOIN academic_years y ON y.id = c.academic_year_id WHERE y.name = '2027-2028'"));
        self::assertSame(6, (int) $this->scalar("SELECT c.grade_level FROM classrooms c JOIN academic_years y ON y.id = c.academic_year_id WHERE y.name = '2027-2028'"));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM classroom_student_enrollments e JOIN academic_years y ON y.id = e.academic_year_id WHERE y.name = '2027-2028' AND e.status = 'active'"));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM classroom_student_enrollments e JOIN academic_years y ON y.id = e.academic_year_id WHERE y.name = '2026-2027' AND e.status = 'active'"), 'This year stays as it was.');
        self::assertSame(6, (int) $this->scalar("SELECT p.grade_level FROM student_profiles p JOIN users u ON u.id = p.user_id WHERE u.normalized_email = 'q-student@example.com'"));
        self::assertSame(1, $this->auditCount('year_end_promotion_applied'));

        // Running it again adds nothing twice.
        $crawler = $owner->request('GET', '/kurum/akademik-yillar/gecis');
        self::assertStringContainsString('var olan sınıfa eklenir', (string) $owner->getResponse()->getContent());
        $owner->submit($crawler->filter('[data-testid="promotion-form"]')->form(), ['confirm' => '1']);
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM classrooms c JOIN academic_years y ON y.id = c.academic_year_id WHERE y.name = '2027-2028'"));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM classroom_student_enrollments e JOIN academic_years y ON y.id = e.academic_year_id WHERE y.name = '2027-2028' AND e.status = 'active'"));
    }

    public function testRejectedWritesLeaveRecordsUnchanged(): void
    {
        $this->bootPeople();
        $refs = $this->seedCurriculum();
        $foreign = $this->seedForeignQuestion($refs['outcome_id']);
        $before = $this->countTable('questions');
        $keys = $this->countTable('question_answer_keys');
        $created = $this->auditCount('question_created');
        $published = $this->auditCount('question_published');

        foreach ([
            ['q-teacher@example.com', 403],
            ['q-student@example.com', 403],
            ['q-staff@example.com', 403],
            ['q-global-teacher@example.com', 403],
        ] as [$email, $status]) {
            $client = $this->browser();
            $this->login($client, $email);
            $client->request('GET', '/kurum/sorular/yeni');
            self::assertResponseStatusCodeSame($status);
        }
        foreach (['q-teacher@example.com', 'q-student@example.com', 'q-staff@example.com'] as $email) {
            $client = $this->browser();
            $this->login($client, $email);
            $client->request('GET', '/kurum/sorular/yeni');
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', '/kurum/sorular/yeni', $this->validCreatePayload($client, $refs));
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', '/kurum/sorular/'.$foreign['platform'].'/incelemeye-gonder', [
                '_token' => $this->csrf($client, 'institution_question_submit'),
            ]);
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', '/kurum/sorular/'.$foreign['platform'].'/yayinla', [
                '_token' => $this->csrf($client, 'institution_question_publish'),
            ]);
            self::assertResponseStatusCodeSame(403);
        }

        $owner = $this->browser();
        $this->login($owner, 'q-owner@example.com');
        foreach ([$foreign['platform'], $foreign['foreign'], 'not-a-reference'] as $reference) {
            $owner->request('GET', '/kurum/sorular/'.$reference);
            self::assertResponseStatusCodeSame(404);
        }
        foreach ([$foreign['platform'], $foreign['foreign']] as $reference) {
            $owner->request('POST', '/kurum/sorular/'.$reference.'/incelemeye-gonder', [
                '_token' => $this->csrf($owner, 'institution_question_submit'),
            ]);
            self::assertResponseStatusCodeSame(404);
            $owner->request('POST', '/kurum/sorular/'.$reference.'/yayinla', [
                '_token' => $this->csrf($owner, 'institution_question_publish'),
            ]);
            self::assertResponseStatusCodeSame(404);
        }
        $owner->request('POST', '/kurum/sorular/yeni', ['_token' => 'bad']);
        self::assertResponseStatusCodeSame(403);
        $crawler = $owner->request('GET', '/kurum/sorular/yeni?ders='.$refs['subject'].'&sinif=1');
        $values = $crawler->selectButton('Taslağı oluştur')->form()->getPhpValues();
        $owner->request('POST', '/kurum/sorular/yeni', array_merge($values, [
            'stem' => 'Lisanssiz soru',
            'option_1' => 'Bir',
            'option_2' => 'Iki',
            'correct' => '1',
            'outcome_ref' => $refs['outcome'],
        ]));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.form-error', 'içerik beyanını onaylamalısın');
        $owner->request('POST', '/kurum/sorular/yeni', array_merge($values, [
            'stem' => 'Eksik',
            'content_license' => '1',
            'option_1' => 'Bir',
            'correct' => '1',
            'outcome_ref' => $refs['outcome'],
        ]));
        self::assertResponseIsSuccessful();
        $owner->request('POST', '/kurum/sorular/yeni', array_merge($values, [
            'stem' => 'Isaretli <b>soru</b>',
            'content_license' => '1',
            'option_1' => 'Bir',
            'option_2' => 'Iki',
            'correct' => '1',
            'outcome_ref' => $refs['outcome'],
        ]));
        self::assertResponseIsSuccessful();
        $owner->request('POST', '/kurum/sorular/yeni', array_merge($values, [
            'stem' => 'Yanlis kazanım',
            'content_license' => '1',
            'option_1' => 'Bir',
            'option_2' => 'Iki',
            'correct' => '1',
            'outcome_ref' => $refs['science_outcome'],
        ]));
        self::assertResponseStatusCodeSame(404);
        $owner->request('GET', '/kurum/sorular/yeni?ders='.$refs['subject'].'&sinif=2');
        self::assertStringContainsString('Bu sınıf ve ders için kullanılabilir kazanım yok.', (string) $owner->getResponse()->getContent());

        self::assertSame($before, $this->countTable('questions'));
        self::assertSame($keys, $this->countTable('question_answer_keys'));
        self::assertSame($created, $this->auditCount('question_created'));
        self::assertSame($published, $this->auditCount('question_published'));
    }

    public function testInvalidSubjectAndGradeDoNotUseDefaults(): void
    {
        $this->bootPeople();
        $refs = $this->seedCurriculum();
        $owner = $this->browser();
        $this->login($owner, 'q-owner@example.com');
        $before = $this->recordCounts();
        $owner->request('GET', '/kurum/sorular/yeni');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Fen kazanimi', (string) $owner->getResponse()->getContent());
        self::assertGreaterThan(0, $owner->getCrawler()->selectButton('Taslağı oluştur')->count());
        $payload = $this->validCreatePayload($owner, $refs);
        $payload['subject_ref'] = $refs['science_subject'];
        $payload['outcome_ref'] = $refs['science_outcome'];
        foreach ([
            ['subject_ref' => ''],
            ['subject_ref' => 'not-a-subject'],
            ['subject_ref' => str_repeat('a', 20)],
            ['grade' => ''],
            ['grade' => '1abc'],
            ['grade' => '13'],
        ] as $override) {
            $owner->request('POST', '/kurum/sorular/yeni', array_merge($payload, $override));
            self::assertResponseIsSuccessful();
        }

        self::assertSame($before, $this->recordCounts());
    }

    public function testOutcomeListQueryCountDoesNotGrow(): void
    {
        $this->bootPeople();
        $this->seedMeasuredOutcomes(2, GradeLevel::Grade1);
        $small = $this->outcomeQueries(GradeLevel::Grade1);
        $this->seedMeasuredOutcomes(6, GradeLevel::Grade2);
        $large = $this->outcomeQueries(GradeLevel::Grade2);

        self::assertGreaterThan(0, $small);
        self::assertSame($small, $large);
    }

    public function testInstitutionLeadershipReviewsStudentReportsOnItsOwnQuestionsOnly(): void
    {
        $this->bootPeople();
        $refs = $this->seedCurriculum();
        $foreign = $this->seedForeignQuestion($refs['outcome_id']);
        $owner = $this->browser();
        $this->login($owner, 'q-owner@example.com');
        $crawler = $owner->request('GET', '/kurum/sorular/yeni?ders='.$refs['subject'].'&sinif=1');
        $values = $crawler->selectButton('Taslağı oluştur')->form()->getPhpValues();
        $owner->request('POST', '/kurum/sorular/yeni', array_merge($values, [
            'stem' => 'Bildirilen kurum sorusu',
            'content_license' => '1',
            'option_1' => 'Bir',
            'option_2' => 'Iki',
            'correct' => '1',
            'outcome_ref' => $refs['outcome'],
        ]));
        self::assertResponseRedirects();
        $adaId = $this->adaQuestionId();

        $this->withKernel(function () use ($adaId): void {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $student = $this->user('q-student@example.com');
            foreach ($em->createQuery('SELECT q FROM '.Question::class.' q')->getResult() as $question) {
                self::assertInstanceOf(Question::class, $question);
                $revision = $em->createQuery('SELECT r FROM '.QuestionRevision::class.' r WHERE r.question = :q')
                    ->setParameter('q', $question->getId(), 'uuid')
                    ->setMaxResults(1)
                    ->getOneOrNullResult();
                self::assertInstanceOf(QuestionRevision::class, $revision);
                $note = $question->getId()->toRfc4122() === $adaId ? 'Ada icin not' : 'Baska kurum notu';
                $em->persist(QuestionReport::open($revision, $student, QuestionReportReason::BrokenQuestion, $note, new \DateTimeImmutable()));
            }
            $em->flush();
        });

        $owner->request('GET', '/kurum/soru-bankasi');
        self::assertSelectorTextContains('[data-testid="iqb-reports"]', '1');
        $crawler = $owner->request('GET', '/kurum/soru-bildirimleri');
        self::assertResponseIsSuccessful();
        $page = (string) $owner->getResponse()->getContent();
        self::assertStringContainsString('Bildirilen kurum sorusu', $page);
        self::assertStringContainsString('Ada icin not', $page);
        self::assertStringNotContainsString('Baska kurum notu', $page);
        self::assertStringNotContainsString('Yabanci soru', $page);
        self::assertStringNotContainsString('Platform sorusu', $page);
        self::assertStringNotContainsString('q-student@example.com', $page);

        foreach ([$foreign['foreign'], $foreign['platform']] as $reference) {
            $owner->request('POST', '/kurum/sorular/'.$reference.'/bildirimleri-kapat', [
                '_token' => $this->csrf($owner, 'institution_question_report_close'),
                'outcome' => 'resolve',
            ]);
            self::assertResponseStatusCodeSame(404);
        }

        $crawler = $owner->request('GET', '/kurum/soru-bildirimleri');
        $owner->submit($crawler->filter('[data-testid="institution-question-reports"] form')->selectButton('Yersiz, kapat')->form());
        self::assertResponseRedirects('/kurum/soru-bildirimleri');
        $owner->followRedirect();
        self::assertSelectorExists('[data-testid="iqr-empty"]');
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM question_reports WHERE status = 'dismissed'"));
        self::assertSame(2, (int) $this->scalar("SELECT COUNT(*) FROM question_reports WHERE status = 'open'"));

        $teacher = $this->browser();
        $this->login($teacher, 'q-teacher@example.com');
        $teacher->request('GET', '/kurum/soru-bildirimleri');
        self::assertResponseStatusCodeSame(403);
    }

    private function outcomeQueries(GradeLevel $grade): int
    {
        return $this->withKernel(static function () use ($grade): int {
            $holder = static::getContainer()->get('doctrine.debug_data_holder');
            $query = static::getContainer()->get(InstitutionWorkspaceQuery::class);
            $subjects = static::getContainer()->get(SubjectRepository::class);
            self::assertInstanceOf(DebugDataHolder::class, $holder);
            self::assertInstanceOf(InstitutionWorkspaceQuery::class, $query);
            self::assertInstanceOf(SubjectRepository::class, $subjects);
            $subject = $subjects->findOneByCode('math');
            self::assertInstanceOf(Subject::class, $subject);
            $holder->reset();
            $query->publishedOutcomeChoices($subject, $grade);
            $count = 0;
            foreach ($holder->getData() as $queries) {
                if (!\is_array($queries)) {
                    continue;
                }
                foreach ($queries as $item) {
                    $statement = \is_array($item) ? ($item['sql'] ?? null) : null;
                    if (\is_string($statement) && '' !== trim($statement)) {
                        ++$count;
                    }
                }
            }

            return $count;
        });
    }

    public function testQuestionImageBindsOnCreateAndCannotBeSubmitted(): void
    {
        if (!\function_exists('imagepng')) {
            self::markTestSkipped('GD PNG support is required.');
        }
        $this->bootPeople();
        $refs = $this->seedCurriculum();
        $owner = $this->browser();
        $this->login($owner, 'q-owner@example.com');
        $owner->request('GET', '/kurum/sorular/yeni?ders='.$refs['subject'].'&sinif=1');
        $path = tempnam(sys_get_temp_dir(), 'qimg');
        self::assertIsString($path);
        file_put_contents($path, $this->pngBytes());
        $owner->request('POST', '/kurum/sorular/yeni', $this->validCreatePayload($owner, $refs), [
            'question_image' => new UploadedFile($path, 'soru.png', 'image/png', null, true),
        ]);
        self::assertResponseRedirects();
        $owner->followRedirect();
        $page = (string) $owner->getResponse()->getContent();
        self::assertStringNotContainsString('image_reference', $page);
        self::assertStringNotContainsString('Görseli tara', $page);
        $reference = basename((string) $owner->getRequest()->getPathInfo());
        $owner->request('POST', '/kurum/sorular/'.$reference.'/gorsel-tara', [
            '_token' => $this->csrf($owner, 'question_image_scan'),
        ]);
        self::assertResponseStatusCodeSame(403);
        $asset = $this->withKernel(static function (): array {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $asset = $em->createQuery('SELECT a FROM '.StoredMediaAsset::class.' a')->getOneOrNullResult();
            self::assertInstanceOf(StoredMediaAsset::class, $asset);

            return [
                'id' => $asset->getId()->toRfc4122(),
                'status' => $asset->getStatus()->value,
                'scan' => $asset->getScanStatus()->value,
            ];
        });
        self::assertIsArray($asset);
        self::assertStringNotContainsString($asset['id'], $page);
        self::assertSame('pending', $asset['status']);
        self::assertSame('pending', $asset['scan']);
        $owner->request('GET', '/kurum/sorular/'.$reference);
        $owner->submit($owner->getCrawler()->selectButton('İncelemeye gönder')->form());
        self::assertResponseRedirects();
        $owner->followRedirect();
        self::assertStringContainsString('Bekleyen görsel incelenemez veya yayımlanamaz.', (string) $owner->getResponse()->getContent());
        self::assertStringContainsString('Taslak', (string) $owner->getResponse()->getContent());
        $reference = basename($owner->getRequest()->getPathInfo());
        $owner->request('POST', '/kurum/sorular/'.$reference.'/yayinla', [
            '_token' => $this->csrf($owner, 'institution_question_publish'),
        ]);
        self::assertResponseRedirects();
        $owner->followRedirect();
        self::assertStringContainsString('Bekleyen görsel incelenemez veya yayımlanamaz.', (string) $owner->getResponse()->getContent());
        self::assertStringContainsString('Taslak', (string) $owner->getResponse()->getContent());
    }

    public function testStaffCannotUploadAQuestionImage(): void
    {
        if (!\function_exists('imagepng')) {
            self::markTestSkipped('GD PNG support is required.');
        }
        $this->bootPeople();
        $refs = $this->seedCurriculum();
        $before = $this->countTable('stored_media_assets');
        $questions = $this->countTable('questions');
        $client = $this->browser();
        $this->login($client, 'q-staff@example.com');
        $client->request('GET', '/kurum');
        $path = tempnam(sys_get_temp_dir(), 'qimg');
        self::assertIsString($path);
        file_put_contents($path, $this->pngBytes());
        $client->request('POST', '/kurum/sorular/yeni', [
            '_token' => $this->csrf($client, 'institution_question_create'),
            'subject_ref' => $refs['subject'],
            'grade' => '1',
            'stem' => 'Yetkisiz gorsel',
            'content_license' => '1',
            'option_1' => 'Bir',
            'option_2' => 'Iki',
            'correct' => '1',
            'outcome_ref' => $refs['outcome'],
        ], [
            'question_image' => new UploadedFile($path, 'soru.png', 'image/png', null, true),
        ]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame($before, $this->countTable('stored_media_assets'));
        self::assertSame($questions, $this->countTable('questions'));
    }

    public function testInstitutionImageSaveFailureRollsBackAndDeletesTheFileOnce(): void
    {
        if (!\function_exists('imagepng')) {
            self::markTestSkipped('GD PNG support is required.');
        }
        $this->bootPeople();
        $refs = $this->seedCurriculum();
        $assets = $this->countTable('stored_media_assets');
        $questions = $this->countTable('questions');
        $revisions = $this->countTable('question_revisions');
        $mediaAudits = $this->auditCount('stored_media_asset_registered');
        $questionAudits = $this->auditCount('question_created');
        $files = $this->questionImageFiles();
        $owner = $this->browser();
        $this->login($owner, 'q-owner@example.com');
        $owner->request('GET', '/kurum/sorular/yeni?ders='.$refs['subject'].'&sinif=1');
        $path = tempnam(sys_get_temp_dir(), 'qimg');
        self::assertIsString($path);
        file_put_contents($path, $this->pngBytes());
        $this->failOnImageInsert($owner);
        $owner->catchExceptions(false);
        try {
            $owner->request('POST', '/kurum/sorular/yeni', $this->validCreatePayload($owner, $refs), [
                'question_image' => new UploadedFile($path, 'soru.png', 'image/png', null, true),
            ]);
            self::fail('The question save error was hidden.');
        } catch (\RuntimeException $exception) {
            if ('db-failed' !== $exception->getMessage()) {
                throw $exception;
            }
        }
        self::assertSame($assets, $this->countTable('stored_media_assets'));
        self::assertSame($questions, $this->countTable('questions'));
        self::assertSame($revisions, $this->countTable('question_revisions'));
        self::assertSame($mediaAudits, $this->auditCount('stored_media_asset_registered'));
        self::assertSame($questionAudits, $this->auditCount('question_created'));
        self::assertSame($files, $this->questionImageFiles());
        self::assertSame([], $this->questionImageParts());
    }

    public function testForeignInstitutionImageReferenceIsRejectedWithoutWritingAQuestion(): void
    {
        if (!\function_exists('imagepng')) {
            self::markTestSkipped('GD PNG support is required.');
        }
        $this->bootPeople();
        $refs = $this->seedCurriculum();
        $before = $this->countTable('questions');
        $this->withKernel(function () use ($refs): void {
            $owner = $this->user('q-owner@example.com');
            $bora = $this->user('q-bora@example.com');
            $institutions = static::getContainer()->get(InstitutionRepository::class);
            $subjects = static::getContainer()->get(SubjectRepository::class);
            $outcomes = static::getContainer()->get(CurriculumLearningOutcomeRepository::class);
            $questions = static::getContainer()->get(QuestionManager::class);
            $images = static::getContainer()->get(QuestionImageRegistrar::class);
            self::assertInstanceOf(InstitutionRepository::class, $institutions);
            self::assertInstanceOf(SubjectRepository::class, $subjects);
            self::assertInstanceOf(CurriculumLearningOutcomeRepository::class, $outcomes);
            self::assertInstanceOf(QuestionManager::class, $questions);
            self::assertInstanceOf(QuestionImageRegistrar::class, $images);
            $ada = $institutions->findOneByName('Ada Koleji');
            $boraSchool = $institutions->findOneByName('Bora Koleji');
            $subject = $subjects->findOneByCode('math');
            $outcome = $outcomes->findOneById(\Symfony\Component\Uid\Uuid::fromString($refs['outcome_id']));
            self::assertInstanceOf(Institution::class, $ada);
            self::assertInstanceOf(Institution::class, $boraSchool);
            self::assertInstanceOf(Subject::class, $subject);
            self::assertInstanceOf(CurriculumLearningOutcome::class, $outcome);
            $staged = $images->stage($owner, QuestionScope::Institution, $ada, $this->pngBytes(), 'image/png');
            $stem = new QuestionContentDocument(QuestionContentDocument::SCHEMA_VERSION, [
                ['type' => 'paragraph', 'text' => 'Ada gorseli'],
                ['type' => 'image_reference', 'mediaId' => $staged->assetId->toRfc4122()],
            ]);
            $questions->createDraftQuestion(
                $owner,
                QuestionScope::Institution,
                $ada,
                $subject,
                GradeLevel::Grade1,
                QuestionType::SingleChoice,
                $stem,
                null,
                [
                    ['stableKey' => 'opt_1', 'content' => QuestionContentDocument::paragraph('Bir'), 'position' => 1],
                    ['stableKey' => 'opt_2', 'content' => QuestionContentDocument::paragraph('Iki'), 'position' => 2],
                ],
                ['correctStableKey' => 'opt_1'],
                [['learningOutcome' => $outcome, 'isPrimary' => true]],
                QuestionDifficulty::Medium,
                'ada_image',
                image: $staged,
            );
            $foreignStem = new QuestionContentDocument(QuestionContentDocument::SCHEMA_VERSION, [
                ['type' => 'paragraph', 'text' => 'Baska kurum'],
                ['type' => 'image_reference', 'mediaId' => $staged->assetId->toRfc4122()],
            ]);
            try {
                $questions->createDraftQuestion(
                    $bora,
                    QuestionScope::Institution,
                    $boraSchool,
                    $subject,
                    GradeLevel::Grade1,
                    QuestionType::SingleChoice,
                    $foreignStem,
                    null,
                    [
                        ['stableKey' => 'opt_1', 'content' => QuestionContentDocument::paragraph('Bir'), 'position' => 1],
                        ['stableKey' => 'opt_2', 'content' => QuestionContentDocument::paragraph('Iki'), 'position' => 2],
                    ],
                    ['correctStableKey' => 'opt_1'],
                    [['learningOutcome' => $outcome, 'isPrimary' => true]],
                    QuestionDifficulty::Medium,
                    'foreign_image',
                );
                self::fail('Foreign image reference was stored.');
            } catch (QuestionException $exception) {
                self::assertSame('question_image_scope', $exception->getMessage());
                self::assertStringNotContainsString($staged->assetId->toRfc4122(), $exception->getMessage());
            }
        });
        self::assertSame($before + 1, $this->countTable('questions'));
        self::assertSame(1, $this->countTable('stored_media_assets'));
    }

    /**
     * @return array{subject: string, science_subject: string, outcome: string, outcome_id: string, science_outcome: string}
     */
    private function seedCurriculum(): array
    {
        /** @var array{subject: string, science_subject: string, outcome: string, outcome_id: string, science_outcome: string} $refs */
        $refs = $this->withKernel(function (): array {
            $actor = $this->user('q-sa@example.com');
            $math = $this->subject($actor, 'math', 'Matematik');
            $science = $this->subject($actor, 'science', 'Fen');
            $outcome = $this->publishedOutcome($actor, $math, GradeLevel::Grade1, 'math', 'Toplama kazanimi');
            $this->publishedOutcome($actor, $math, GradeLevel::Grade1, 'math_draft', 'Taslak kazanimi', false);
            $other = $this->publishedOutcome($actor, $science, GradeLevel::Grade1, 'science', 'Fen kazanimi');
            $hasher = static::getContainer()->get(InvitationCodeDigestHasher::class);
            self::assertInstanceOf(InvitationCodeDigestHasher::class, $hasher);

            return [
                'subject' => $hasher->workspaceReference('subject', $math->getId()),
                'science_subject' => $hasher->workspaceReference('subject', $science->getId()),
                'outcome' => $hasher->workspaceReference('learning_outcome', $outcome->getId()),
                'outcome_id' => $outcome->getId()->toRfc4122(),
                'science_outcome' => $hasher->workspaceReference('learning_outcome', $other->getId()),
            ];
        });

        return $refs;
    }

    private function seedMeasuredOutcomes(int $count, GradeLevel $grade): void
    {
        $this->withKernel(function () use ($count, $grade): void {
            $actor = $this->user('q-sa@example.com');
            $math = $this->subject($actor, 'math', 'Matematik');
            $programs = static::getContainer()->get(CurriculumProgramManager::class);
            $units = static::getContainer()->get(CurriculumUnitManager::class);
            $topics = static::getContainer()->get(CurriculumTopicManager::class);
            $outcomes = static::getContainer()->get(CurriculumLearningOutcomeManager::class);
            self::assertInstanceOf(CurriculumProgramManager::class, $programs);
            self::assertInstanceOf(CurriculumUnitManager::class, $units);
            self::assertInstanceOf(CurriculumTopicManager::class, $topics);
            self::assertInstanceOf(CurriculumLearningOutcomeManager::class, $outcomes);
            $program = $programs->createDraft($math, $actor, $grade, 'prog_'.$count, 'Program '.$count, '1.0', 'prog_'.$count);
            $unit = $units->create($program, $actor, 'u_'.$count, 'Unite', 1, 'unit_'.$count);
            $topic = $topics->createRoot($unit, $actor, 't_'.$count, 'Konu', 1, 'topic_'.$count);
            for ($index = 1; $index <= $count; ++$index) {
                $outcomes->create($topic, $actor, 'lo_'.$count.'_'.$index, 'Kazanim '.$index, $index, 'outcome_'.$count.'_'.$index);
            }
            $programs->publish($program, $actor, 'publish_'.$count);
        });
    }

    /**
     * @return array{platform: string, foreign: string}
     */
    private function seedForeignQuestion(string $outcomeId): array
    {
        /** @var array{platform: string, foreign: string} $refs */
        $refs = $this->withKernel(function () use ($outcomeId): array {
            $questions = static::getContainer()->get(QuestionManager::class);
            $outcomes = static::getContainer()->get(CurriculumLearningOutcomeRepository::class);
            $hasher = static::getContainer()->get(InvitationCodeDigestHasher::class);
            self::assertInstanceOf(QuestionManager::class, $questions);
            self::assertInstanceOf(CurriculumLearningOutcomeRepository::class, $outcomes);
            self::assertInstanceOf(InvitationCodeDigestHasher::class, $hasher);
            $outcome = $outcomes->findOneById(\Symfony\Component\Uid\Uuid::fromString($outcomeId));
            self::assertInstanceOf(CurriculumLearningOutcome::class, $outcome);
            $options = [
                ['stableKey' => 'opt_1', 'content' => QuestionContentDocument::paragraph('Bir'), 'position' => 1],
                ['stableKey' => 'opt_2', 'content' => QuestionContentDocument::paragraph('Iki'), 'position' => 2],
            ];
            $answer = ['correctStableKey' => 'opt_1'];
            $subject = $outcome->getCurriculumProgram()->getSubject();
            $platform = $questions->createDraftQuestion($this->user('q-head@example.com'), QuestionScope::Platform, null, $subject, GradeLevel::Grade1, QuestionType::SingleChoice, QuestionContentDocument::paragraph('Platform sorusu'), null, $options, $answer, [['learningOutcome' => $outcome, 'isPrimary' => true]], QuestionDifficulty::Medium, 'seed_platform');
            $foreign = $questions->createDraftQuestion($this->user('q-bora@example.com'), QuestionScope::Institution, $this->institution('Bora Koleji'), $subject, GradeLevel::Grade1, QuestionType::SingleChoice, QuestionContentDocument::paragraph('Yabanci soru'), null, $options, $answer, [['learningOutcome' => $outcome, 'isPrimary' => true]], QuestionDifficulty::Medium, 'seed_foreign');

            return [
                'platform' => $hasher->workspaceReference('question', $platform->getId()),
                'foreign' => $hasher->workspaceReference('question', $foreign->getId()),
            ];
        });

        return $refs;
    }

    private function bootPeople(): void
    {
        $this->createActive('q-sa@example.com', UserRole::SuperAdmin);
        $this->createActive('q-head@example.com', UserRole::HeadTeacher);
        $this->createActive('q-owner@example.com', UserRole::User, 'Ada', 'Yilmaz');
        $this->createActive('q-manager@example.com', UserRole::User, 'Mert', 'Kaya');
        $this->createActive('q-teacher@example.com', UserRole::Teacher, 'Ece', 'Ozturk');
        $this->createActive('q-staff@example.com', UserRole::User, 'Selin', 'Arslan');
        $this->createActive('q-student@example.com', UserRole::Student, 'Can', 'Aydin');
        $this->createActive('q-global-teacher@example.com', UserRole::Teacher);
        $this->createActive('q-bora@example.com', UserRole::User, 'Bora', 'Demir');
        $this->openInstitution('q-owner@example.com', 'Ada Koleji');
        $this->openInstitution('q-bora@example.com', 'Bora Koleji');
        $this->addMember('q-owner@example.com', 'q-manager@example.com', InstitutionMembershipRole::Manager, 'Ada Koleji');
        $this->addMember('q-owner@example.com', 'q-teacher@example.com', InstitutionMembershipRole::Teacher, 'Ada Koleji');
        $this->addMember('q-owner@example.com', 'q-staff@example.com', InstitutionMembershipRole::Staff, 'Ada Koleji');
        $this->addMember('q-owner@example.com', 'q-student@example.com', InstitutionMembershipRole::Student, 'Ada Koleji');
    }

    private function publishedOutcome(User $actor, Subject $subject, GradeLevel $grade, string $suffix, string $description, bool $publish = true): CurriculumLearningOutcome
    {
        $programs = static::getContainer()->get(CurriculumProgramManager::class);
        $units = static::getContainer()->get(CurriculumUnitManager::class);
        $topics = static::getContainer()->get(CurriculumTopicManager::class);
        $outcomes = static::getContainer()->get(CurriculumLearningOutcomeManager::class);
        self::assertInstanceOf(CurriculumProgramManager::class, $programs);
        self::assertInstanceOf(CurriculumUnitManager::class, $units);
        self::assertInstanceOf(CurriculumTopicManager::class, $topics);
        self::assertInstanceOf(CurriculumLearningOutcomeManager::class, $outcomes);
        $program = $programs->createDraft($subject, $actor, $grade, 'prog_'.$suffix, 'Program', '1.0', 'prog_'.$suffix);
        $unit = $units->create($program, $actor, 'u_'.$suffix, 'Unite', 1, 'unit_'.$suffix);
        $topic = $topics->createRoot($unit, $actor, 't_'.$suffix, 'Konu', 1, 'topic_'.$suffix);
        $outcome = $outcomes->create($topic, $actor, 'lo_'.$suffix, $description, 1, 'outcome_'.$suffix);
        if ($publish) {
            $programs->publish($program, $actor, 'publish_'.$suffix);
        }

        return $outcome;
    }

    private function subject(User $actor, string $code, string $name): Subject
    {
        $subjects = static::getContainer()->get(SubjectManager::class);
        $repo = static::getContainer()->get(SubjectRepository::class);
        self::assertInstanceOf(SubjectManager::class, $subjects);
        self::assertInstanceOf(SubjectRepository::class, $repo);
        if (!$repo->findOneByCode($code) instanceof Subject) {
            $subjects->create($actor, $code, $name, 'subject');
        }
        $subject = $repo->findOneByCode($code);
        self::assertInstanceOf(Subject::class, $subject);

        return $subject;
    }

    private function createActive(string $email, UserRole $role, string $first = 'Ayse', string $last = 'Yilmaz'): void
    {
        $this->withKernel(static function () use ($email, $role, $first, $last): void {
            $factory = static::getContainer()->get(UserFactory::class);
            $lifecycle = static::getContainer()->get(UserAccountLifecycle::class);
            $users = static::getContainer()->get(UserRepository::class);
            self::assertInstanceOf(UserFactory::class, $factory);
            self::assertInstanceOf(UserAccountLifecycle::class, $lifecycle);
            self::assertInstanceOf(UserRepository::class, $users);
            $initial = $role->isPrivilegedBootstrapRole() ? UserRole::Teacher : $role;
            $user = $factory->createAndPersist($email, self::PASSWORD, $first, $last, $initial);
            if (UserStatus::PendingVerification === $user->getStatus()) {
                $lifecycle->markEmailVerifiedAndActivate($user);
            }
            if ($initial !== $role) {
                $user->addGlobalRole($role);
                $users->save($user);
            }
        });
    }

    private function browser(): KernelBrowser
    {
        self::ensureKernelShutdown();

        return static::createClient();
    }

    private function login(KernelBrowser $client, string $email): void
    {
        $crawler = $client->request('GET', '/giris');
        $client->submit($crawler->selectButton('Giriş yap')->form([
            '_username' => $email,
            '_password' => self::PASSWORD,
        ]));
    }

    private function csrf(KernelBrowser $client, string $intention): string
    {
        $session = $client->getRequest()->getSession();
        $stack = $client->getContainer()->get('request_stack');
        self::assertInstanceOf(RequestStack::class, $stack);
        $stack->push($client->getRequest());
        try {
            $tokens = $client->getContainer()->get('security.csrf.token_manager');
            self::assertInstanceOf(CsrfTokenManagerInterface::class, $tokens);
            $value = $tokens->getToken($intention)->getValue();
            $session->save();

            return $value;
        } finally {
            $stack->pop();
        }
    }

    /**
     * @param array{subject: string, outcome: string, science_outcome: string} $refs
     *
     * @return array<string, string>
     */
    private function validCreatePayload(KernelBrowser $client, array $refs): array
    {
        return [
            '_token' => $this->csrf($client, 'institution_question_create'),
            'subject_ref' => $refs['subject'],
            'grade' => '1',
            'stem' => 'Gecerli soru',
            'content_license' => '1',
            'option_1' => 'Bir',
            'option_2' => 'Iki',
            'correct' => '1',
            'outcome_ref' => $refs['outcome'],
        ];
    }

    /**
     * @return array<string, int>
     */
    private function recordCounts(): array
    {
        return [
            'questions' => $this->countTable('questions'),
            'revisions' => $this->countTable('question_revisions'),
            'options' => $this->countTable('question_revision_options'),
            'keys' => $this->countTable('question_answer_keys'),
            'created' => $this->auditCount('question_created'),
            'submitted' => $this->auditCount('question_submitted_for_review'),
            'published' => $this->auditCount('question_published'),
        ];
    }

    private function countTable(string $table): int
    {
        return (int) $this->scalar('SELECT COUNT(*) FROM '.$table);
    }

    private function auditCount(string $action): int
    {
        return (int) $this->scalar('SELECT COUNT(*) FROM security_audit_events WHERE action = ?', [$action]);
    }

    private function failOnImageInsert(KernelBrowser $client): void
    {
        $client->disableReboot();
        $em = $client->getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $em->getEventManager()->addEventListener(\Doctrine\ORM\Events::onFlush, new class {
            public function onFlush(\Doctrine\ORM\Event\OnFlushEventArgs $args): void
            {
                foreach ($args->getObjectManager()->getUnitOfWork()->getScheduledEntityInsertions() as $entity) {
                    if ($entity instanceof StoredMediaAsset) {
                        throw new \RuntimeException('db-failed');
                    }
                }
            }
        });
    }

    /**
     * @return list<string>
     */
    private function questionImageFiles(): array
    {
        return $this->questionImageMatches(static fn (\SplFileInfo $file): bool => $file->isFile() && !str_ends_with($file->getFilename(), '.part'));
    }

    /**
     * @return list<string>
     */
    private function questionImageParts(): array
    {
        return $this->questionImageMatches(static fn (\SplFileInfo $file): bool => $file->isFile() && str_ends_with($file->getFilename(), '.part'));
    }

    /**
     * @param callable(\SplFileInfo): bool $match
     *
     * @return list<string>
     */
    private function questionImageMatches(callable $match): array
    {
        $root = \dirname(__DIR__, 2).\DIRECTORY_SEPARATOR.'var'.\DIRECTORY_SEPARATOR.'question-images';
        if (!is_dir($root)) {
            return [];
        }
        $found = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($match($file)) {
                $found[] = $file->getPathname();
            }
        }
        sort($found);

        return $found;
    }

    private function adaQuestionId(): string
    {
        $id = $this->withKernel(static function (): string {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $question = $em->createQuery('SELECT q FROM '.Question::class.' q JOIN q.institution i WHERE i.name = :name')
                ->setParameter('name', 'Ada Koleji')
                ->getOneOrNullResult();
            self::assertInstanceOf(Question::class, $question);

            return $question->getId()->toRfc4122();
        });

        return \is_string($id) ? $id : '';
    }

    private function questionColumn(string $column): string
    {
        return (string) $this->scalar(
            'SELECT q.'.$column.' FROM questions q INNER JOIN institutions i ON i.id = q.institution_id WHERE i.name = ?',
            ['Ada Koleji'],
        );
    }

    private function questionInstitution(): string
    {
        return (string) $this->scalar(
            'SELECT i.name FROM questions q INNER JOIN institutions i ON i.id = q.institution_id WHERE q.scope = ?',
            ['institution'],
        );
    }

    /**
     * @param list<mixed> $params
     */
    private function scalar(string $sql, array $params = []): int|string
    {
        $value = $this->withKernel(static function () use ($sql, $params): mixed {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);

            return $em->getConnection()->fetchOne($sql, $params);
        });

        return \is_int($value) || \is_string($value) ? $value : '';
    }

    private function institutionId(string $name): string
    {
        $id = $this->withKernel(fn (): string => $this->institution($name)->getId()->toRfc4122());

        return \is_string($id) ? $id : '';
    }

    private function openInstitution(string $ownerEmail, string $name): void
    {
        $this->withKernel(function () use ($ownerEmail, $name): void {
            $creator = static::getContainer()->get(InstitutionCreator::class);
            self::assertInstanceOf(InstitutionCreator::class, $creator);
            $creator->create($this->user('q-sa@example.com'), $this->user($ownerEmail), $name, InstitutionType::School, 'setup');
        });
        $this->withKernel(function () use ($name): void {
            $status = static::getContainer()->get(InstitutionStatusManager::class);
            self::assertInstanceOf(InstitutionStatusManager::class, $status);
            $status->activate($this->institution($name), $this->user('q-sa@example.com'), 'activate');
        });
    }

    private function addMember(string $actorEmail, string $subjectEmail, InstitutionMembershipRole $role, string $institutionName): void
    {
        $this->withKernel(function () use ($actorEmail, $subjectEmail, $role, $institutionName): void {
            $manager = static::getContainer()->get(InstitutionMembershipManager::class);
            self::assertInstanceOf(InstitutionMembershipManager::class, $manager);
            $manager->addMember($this->institution($institutionName), $this->user($actorEmail), $this->user($subjectEmail), $role, 'add_member');
        });
    }

    private function institution(string $name): Institution
    {
        $repo = static::getContainer()->get(InstitutionRepository::class);
        self::assertInstanceOf(InstitutionRepository::class, $repo);
        $institution = $repo->findOneByName($name);
        self::assertInstanceOf(Institution::class, $institution);

        return $institution;
    }

    private function user(string $email): User
    {
        $user = $this->findUser($email);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function findUser(string $email): ?User
    {
        $repo = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $repo);

        return $repo->findOneByEmail($email);
    }

    private function withKernel(\Closure $callback): mixed
    {
        $kernel = static::createKernel();
        $kernel->boot();
        try {
            return $callback();
        } finally {
            $kernel->shutdown();
            static::ensureKernelShutdown();
        }
    }

    private function purge(): void
    {
        try {
            self::ensureKernelShutdown();
            self::bootKernel();
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $connection = $em->getConnection();
            if ($connection->createSchemaManager()->tablesExist(['curriculum_topics'])) {
                $connection->executeStatement('DELETE FROM curriculum_topics WHERE parent_id IS NOT NULL');
            }
            QuestionBankDbCleanup::deleteTables($connection, [
                'curriculum_learning_outcomes',
                'curriculum_topics',
                'curriculum_units',
                'curriculum_programs',
                'subjects',
                'institution_memberships',
                'institutions',
                'student_profiles',
                'security_audit_events',
                'users',
            ]);
            self::ensureKernelShutdown();
        } catch (\Throwable) {
        }
    }

    private function pngBytes(): string
    {
        $image = imagecreatetruecolor(8, 8);
        self::assertInstanceOf(\GdImage::class, $image);
        ob_start();
        imagepng($image);
        imagedestroy($image);
        $bytes = ob_get_clean();
        self::assertIsString($bytes);

        return $bytes;
    }
}
