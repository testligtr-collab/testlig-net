<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Dto\HomeworkTeacherClassroomSummary;
use App\Entity\InstitutionMembership;
use App\Entity\User;
use App\Service\Homework\HomeworkTeacherHome;
use App\Tests\Support\HomeworkTestFixtures;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Teacher block of /calisma-alani: open-scope classrooms, distinct active students, the actor's
 * own not-yet-due homework and submitted answers waiting for the actor's evaluation. The clock is
 * frozen at 2026-11-10 09:00 UTC; the default homework is due 2026-11-12 18:30 Europe/Istanbul.
 */
final class HomeworkTeacherHomeTest extends KernelTestCase
{
    use HomeworkTestFixtures;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->rebindDeliveryFixtures();
        $this->cleanupHomework();
    }

    protected function tearDown(): void
    {
        $this->resetClock();
        if (isset($this->em)) {
            if (!$this->em->isOpen()) {
                $this->resetDoctrineDelivery();
            }
            $this->cleanupHomework();
        }
        parent::tearDown();
    }

    public function testCountsFollowOwnAssignmentsSubmissionsAndDueDate(): void
    {
        $ctx = $this->homeworkContext('hth-own');
        $users = $this->users($this->enrollStudents($ctx, 3));
        $clock = $this->freezeClock();
        $assignment = $this->assignClassroomHomework($ctx, 'Kesirler ödevi');
        $waiting = $this->studentSubmit($users[0], $assignment, 'Gizli öğrenci yanıtı');
        $evaluated = $this->studentSubmit($users[1], $assignment);
        $this->studentDraft($users[2], $assignment, 'Gizli taslak metni');
        $this->homeworkEvaluationManager()->record($ctx['teacher'], $evaluated->getId(), 'reviewed', 'Tamam.', null);

        $view = $this->teacherHome()->forActor($ctx['teacher']);
        self::assertNotNull($view);
        self::assertSame(['hth-own 9-A'], $this->names($view->classrooms));
        self::assertFalse($view->withInstitution);
        self::assertSame([3, 1], [$view->classrooms[0]->studentCount, $view->classrooms[0]->activeHomeworkCount]);
        self::assertSame([3, 1, 1], [$view->studentCount, $view->activeHomeworkCount, $view->pendingCount]);
        self::assertCount(1, $view->pending);
        self::assertSame($waiting->getId()->toRfc4122(), $view->pending[0]->submissionId);
        self::assertSame('Kesirler ödevi', $view->pending[0]->title);
        self::assertSame('hth-own 9-A', $view->pending[0]->classroomName);
        self::assertSame('A U', $view->pending[0]->studentDisplayName);
        self::assertSame('10.11.2026 12:00', $view->pending[0]->submittedAtLocal);
        $json = (string) json_encode($view, \JSON_UNESCAPED_UNICODE);
        self::assertStringNotContainsString('Gizli öğrenci yanıtı', $json);
        self::assertStringNotContainsString('Gizli taslak', $json);

        // Past the due date the homework is no longer active, but the answer still waits.
        $clock->modify('+3 days');
        $view = $this->teacherHome()->forActor($ctx['teacher']);
        self::assertNotNull($view);
        self::assertSame([0, 1], [$view->activeHomeworkCount, $view->pendingCount]);
        self::assertSame(0, $view->classrooms[0]->activeHomeworkCount);
    }

    public function testForeignTeacherCoTeacherOwnerStudentAndEndedAssignmentSeeNoForeignWork(): void
    {
        $ctx = $this->homeworkContext('hth-iso');
        $users = $this->users($this->enrollStudents($ctx, 2));
        $this->freezeClock();
        $assignment = $this->assignClassroomHomework($ctx, 'Gizli sınıf ödevi');
        $this->studentSubmit($users[0], $assignment);
        $co = $this->addCoTeacher($ctx, 'hth-iso-co@example.com');
        $other = $this->homeworkContext('hth-iso2');
        $home = $this->teacherHome();
        $submissions = $this->homeworkTeacherSubmissionQuery();

        $otherView = $home->forActor($other['teacher']);
        self::assertNotNull($otherView);
        self::assertSame(['hth-iso2 9-A'], $this->names($otherView->classrooms));
        self::assertSame([0, 0, 0], [$otherView->studentCount, $otherView->activeHomeworkCount, $otherView->pendingCount]);
        self::assertSame([], $otherView->pending);
        self::assertSame(0, $submissions->pendingEvaluations($other['teacher'], 8)->total);

        // The co-teacher teaches the class (roster size is theirs to see) but neither assigned
        // nor authored the homework, so it is neither active for them nor theirs to evaluate.
        $coView = $home->forActor($co['user']);
        self::assertNotNull($coView);
        self::assertSame([2, 0, 0], [$coView->studentCount, $coView->activeHomeworkCount, $coView->pendingCount]);

        self::assertNull($home->forActor($ctx['owner']));
        self::assertNull($home->forActor($ctx['sa']));
        self::assertNull($home->forActor($users[1]));
        self::assertSame(0, $submissions->pendingEvaluations($ctx['owner'], 8)->total);

        self::assertSame(1, $submissions->pendingEvaluations($ctx['teacher'], 8)->total);
        $this->teacherManager()->endAssignment($ctx['assignment'], $ctx['owner'], 'ended');
        self::assertNull($home->forActor($ctx['teacher']));
        self::assertSame(0, $submissions->pendingEvaluations($ctx['teacher'], 8)->total);
    }

    public function testStatementCountDoesNotGrowWithStudentsAndPendingListIsCapped(): void
    {
        $holder = static::getContainer()->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $holder);

        $measure = function (string $prefix, int $students) use ($holder): int {
            $ctx = $this->homeworkContext($prefix);
            $users = $this->users($this->enrollStudents($ctx, $students));
            $this->freezeClock();
            $assignment = $this->assignClassroomHomework($ctx);
            foreach ($users as $index => $user) {
                $this->studentSubmit($user, $assignment, 'Yanıt '.$index);
            }
            $home = $this->teacherHome();
            $home->forActor($ctx['teacher']); // warm-up

            $holder->reset();
            $view = $home->forActor($ctx['teacher']);
            $statements = $this->recordedStatements($holder);

            self::assertNotNull($view);
            self::assertSame([$students, $students], [$view->studentCount, $view->pendingCount]);
            self::assertCount(min($students, HomeworkTeacherHome::PENDING_LIMIT), $view->pending);

            return $statements;
        };

        $small = $measure('hth-n-s', 2);
        $large = $measure('hth-n-l', HomeworkTeacherHome::PENDING_LIMIT + 2);

        self::assertSame($small, $large, 'Teacher home SQL must not grow with students or submissions.');
        self::assertLessThanOrEqual(4, $large);
    }

    private function teacherHome(): HomeworkTeacherHome
    {
        $home = static::getContainer()->get(HomeworkTeacherHome::class);
        self::assertInstanceOf(HomeworkTeacherHome::class, $home);

        return $home;
    }

    /**
     * @param list<InstitutionMembership> $memberships
     *
     * @return list<User>
     */
    private function users(array $memberships): array
    {
        return array_map(static fn (InstitutionMembership $membership): User => $membership->getUser(), $memberships);
    }

    /**
     * @param list<HomeworkTeacherClassroomSummary> $classrooms
     *
     * @return list<string>
     */
    private function names(array $classrooms): array
    {
        return array_map(static fn (HomeworkTeacherClassroomSummary $classroom): string => $classroom->name, $classrooms);
    }

    private function recordedStatements(DebugDataHolder $holder): int
    {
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
    }
}
