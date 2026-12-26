<?php

declare(strict_types=1);

namespace App\Tests\Assessment;

use App\Assessment\ManualGrading\TeacherGradingQueue;
use App\Entity\AssessmentDelivery;
use App\Enum\AssessmentScoringFailureReason;
use App\Enum\InstitutionMembershipRole;
use App\Enum\ScoringRunStatus;
use App\Exception\AssessmentScoringException;
use App\Tests\Support\AssessmentScoringTestFixtures;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Uid\Uuid;

/**
 * M13 elle puanlama kuyruğu: lists only pending open-ended answers of one class assignment,
 * only to those who may grade them, and grades through ManualAssessmentGradingManager.
 */
final class TeacherGradingQueueTest extends KernelTestCase
{
    use AssessmentScoringTestFixtures;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $this->rebindDeliveryFixtures();
        $this->cleanupDeliveryFixtures();
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        if (isset($this->em)) {
            $this->cleanupDeliveryFixtures();
        }
        parent::tearDown();
    }

    public function testTeacherSeesAndGradesThePendingAnswerOthersDoNot(): void
    {
        [$attempt, $run, $fx] = $this->submitAndScorePendingManual('tgq1');
        unset($attempt);
        $queue = static::getContainer()->get(TeacherGradingQueue::class);
        self::assertInstanceOf(TeacherGradingQueue::class, $queue);
        $delivery = $this->em->find(AssessmentDelivery::class, $fx['delivery']->getId());
        self::assertInstanceOf(AssessmentDelivery::class, $delivery);

        self::assertSame(1, $queue->pendingCount($delivery));
        $rows = $queue->pendingFor($this->reloadUser($fx['teacher']->getId()), $delivery);
        self::assertCount(1, $rows);
        self::assertSame('2,5', $rows[0]['maximum']);

        $staff = $this->activeUser('tgq1-staff@example.com');
        $institution = $this->em->find(\App\Entity\Institution::class, $fx['institution']->getId());
        self::assertInstanceOf(\App\Entity\Institution::class, $institution);
        $this->membershipManager()->addMember($institution, $this->reloadUser($fx['owner']->getId()), $staff, InstitutionMembershipRole::Staff, 'add_staff');
        self::assertSame([], $queue->pendingFor($this->reloadUser($staff->getId()), $delivery), 'Staff may not grade.');
        self::assertSame([], $queue->pendingFor($this->reloadUser($fx['student']->getId()), $delivery), 'The student may not grade.');
        self::assertCount(1, $queue->pendingFor($this->reloadUser($fx['teacher']->getId()), $delivery), 'A denial leaves the EntityManager usable.');

        try {
            $queue->grade($this->reloadUser($fx['teacher']->getId()), $delivery, $rows[0]['id'], '3');
            self::fail('More than the question is worth.');
        } catch (AssessmentScoringException $e) {
            self::assertSame(AssessmentScoringFailureReason::InvalidInput, $e->getReason());
        }
        try {
            $queue->grade($this->reloadUser($fx['teacher']->getId()), $delivery, Uuid::v7()->toRfc4122(), '1');
            self::fail('Unknown item.');
        } catch (AssessmentScoringException $e) {
            self::assertSame(AssessmentScoringFailureReason::ItemNotFound, $e->getReason());
        }
        try {
            $queue->grade($this->reloadUser($staff->getId()), $delivery, $rows[0]['id'], '1');
            self::fail('Staff may not grade.');
        } catch (AssessmentScoringException $e) {
            self::assertSame(AssessmentScoringFailureReason::Unauthorized, $e->getReason());
        }

        $this->resetDoctrineDelivery();
        $delivery = $this->em->find(AssessmentDelivery::class, $fx['delivery']->getId());
        self::assertInstanceOf(AssessmentDelivery::class, $delivery);
        $queue = static::getContainer()->get(TeacherGradingQueue::class);
        self::assertInstanceOf(TeacherGradingQueue::class, $queue);
        $queue->grade($this->reloadUser($fx['teacher']->getId()), $delivery, $rows[0]['id'], '2,5');
        self::assertSame(ScoringRunStatus::Completed, $this->reloadScoringRun($run->getId())->getStatus());
        self::assertSame(0, $queue->pendingCount($delivery));
        try {
            $queue->grade($this->reloadUser($fx['teacher']->getId()), $delivery, $rows[0]['id'], '1');
            self::fail('Already graded.');
        } catch (AssessmentScoringException $e) {
            self::assertSame(AssessmentScoringFailureReason::ItemNotFound, $e->getReason());
        }
    }
}
