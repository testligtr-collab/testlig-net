<?php

declare(strict_types=1);

namespace App\Tests\Report;

use App\Report\Bot\PracticeRecommendationPlanner;
use App\Report\National\NationalReportFilter;
use App\Report\National\NationalReportQuery;
use App\Tests\Support\AssessmentScoringTestFixtures;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\NativeClock;

/**
 * Practice bot preview (step C): plans per student, never writes anything.
 */
final class PracticeRecommendationPlannerTest extends KernelTestCase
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

    public function testDistributeFillsWeakestFirstAndStopsAtTen(): void
    {
        $weak = [
            ['id' => 'a', 'code' => 'A', 'description' => '', 'items' => 5, 'percent' => 20],
            ['id' => 'b', 'code' => 'B', 'description' => '', 'items' => 5, 'percent' => 40],
            ['id' => 'c', 'code' => 'C', 'description' => '', 'items' => 5, 'percent' => 60],
        ];
        $full = ['a' => array_fill(0, 10, 'q'), 'b' => array_fill(0, 10, 'q'), 'c' => array_fill(0, 10, 'q')];
        self::assertSame(['a' => 4, 'b' => 3, 'c' => 3], PracticeRecommendationPlanner::distribute($weak, $full));

        $thin = ['a' => ['q1'], 'b' => array_fill(0, 3, 'q'), 'c' => []];
        $planned = PracticeRecommendationPlanner::distribute($weak, $thin);
        self::assertSame(['a' => 1, 'b' => 3], $planned, 'Short pool: plan only what exists.');
        self::assertSame([], PracticeRecommendationPlanner::distribute($weak, []));
    }

    public function testPlanReadsReleasedResultsWithoutWriting(): void
    {
        [$attempt, $run, $fx] = $this->submitAndScoreClassroomAttempt('prp1');
        $this->releases()->release($this->reloadScoringRun($run->getId()), $this->reloadUser($fx['owner']->getId()), 'release_prp1');
        $filter = new NationalReportFilter(assessmentId: $attempt->getAssessment()->getId());
        $query = new NationalReportQuery($this->connection(), 1);

        $rows = $query->studentOutcomeRows($filter);
        foreach ($rows as $row) {
            self::assertGreaterThanOrEqual(NationalReportQuery::MIN_ITEMS, $row['items']);
            self::assertLessThanOrEqual($row['items'], $row['correct']);
        }
        $writes = (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM assessments');

        $plan = (new PracticeRecommendationPlanner($query))->plan($filter);
        self::assertSame(\count(array_unique(array_column($rows, 'user'))), $plan['totals']['with_data']);
        self::assertSame($plan['totals']['with_data'], $plan['totals']['ready'] + $plan['totals']['short'] + $plan['totals']['strong']);
        foreach ($plan['students'] as $student) {
            self::assertLessThanOrEqual(PracticeRecommendationPlanner::QUESTIONS_PER_SET, $student['planned']);
        }
        self::assertSame($writes, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM assessments'), 'Preview creates no test.');
    }

    private function connection(): Connection
    {
        $connection = static::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
