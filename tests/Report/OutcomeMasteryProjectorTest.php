<?php

declare(strict_types=1);

namespace App\Tests\Report;

use App\Report\OutcomeMasteryProjector;
use App\Tests\Support\AssessmentScoringTestFixtures;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;

/**
 * Görev 84 PR A: only released institution results feed the mastery snapshot.
 */
final class OutcomeMasteryProjectorTest extends KernelTestCase
{
    use AssessmentScoringTestFixtures;

    protected function setUp(): void
    {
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

    public function testReleaseFillsAndWithdrawClearsTheSnapshot(): void
    {
        [$attempt, $run, $fx] = $this->submitAndScoreClassroomAttempt('oms1');
        $studentId = $attempt->getUser()->getId();
        $this->projector()->rebuildForUser($studentId);
        self::assertSame(0, $this->total($studentId), 'Scored but unreleased results stay out.');

        $release = $this->releases()->release(
            $this->reloadScoringRun($run->getId()),
            $this->reloadUser($fx['owner']->getId()),
            'release_oms',
        );
        $total = $this->total($studentId);
        self::assertGreaterThan(0, $total);
        $scored = (int) $this->em->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM assessment_item_scores WHERE scoring_run_id = ? AND outcome IN ('correct','incorrect','unanswered','manually_graded')",
            [$run->getId()->toBinary()],
        );
        self::assertSame($scored, $total, 'Each counted item is counted once.');

        $this->releases()->withdraw($this->reloadRelease($release->getId()), $this->reloadUser($fx['owner']->getId()), 'withdraw_oms');
        self::assertSame(0, $this->total($studentId));
    }

    public function testRebuildCommandMatchesIncrementalState(): void
    {
        [$attempt, $run, $fx] = $this->submitAndScoreClassroomAttempt('oms2');
        $studentId = $attempt->getUser()->getId();
        $this->releases()->release($this->reloadScoringRun($run->getId()), $this->reloadUser($fx['owner']->getId()), 'release_oms2');
        $before = $this->total($studentId);
        $this->em->getConnection()->executeStatement('DELETE FROM outcome_mastery_snapshots');

        $application = new Application(self::$kernel ?? self::bootKernel());
        $tester = new CommandTester($application->find('app:reports:rebuild'));
        $tester->execute(['--dry-run' => true]);
        self::assertStringContainsString('students would be rebuilt', $tester->getDisplay());
        self::assertSame(0, $this->total($studentId));

        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
        self::assertSame($before, $this->total($studentId));
    }

    private function total(Uuid $userId): int
    {
        return (int) $this->em->getConnection()->fetchOne(
            'SELECT COALESCE(SUM(total_count), 0) FROM outcome_mastery_snapshots WHERE user_id = ?',
            [$userId->toBinary()],
        );
    }

    private function projector(): OutcomeMasteryProjector
    {
        $p = static::getContainer()->get(OutcomeMasteryProjector::class);
        self::assertInstanceOf(OutcomeMasteryProjector::class, $p);

        return $p;
    }
}
