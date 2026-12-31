<?php

declare(strict_types=1);

namespace App\Tests\Report;

use App\Report\National\NationalReportFilter;
use App\Report\National\NationalReportQuery;
use App\Tests\Support\AssessmentScoringTestFixtures;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Uid\Uuid;

/**
 * Türkiye-wide report: only released results count; small groups never show numbers.
 */
final class NationalReportQueryTest extends KernelTestCase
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

    public function testReleasedResultsCountAndSmallGroupsStayHidden(): void
    {
        [$attempt, $run, $fx] = $this->submitAndScoreClassroomAttempt('nrq1');
        $open = $this->query(1);
        $assessmentFilter = new NationalReportFilter(assessmentId: $attempt->getAssessment()->getId());
        self::assertSame(0, $open->summary($assessmentFilter)['students'], 'Scored but unreleased results stay out.');

        $this->releases()->release($this->reloadScoringRun($run->getId()), $this->reloadUser($fx['owner']->getId()), 'release_nrq1');
        $scored = (int) $this->connection()->fetchOne(
            "SELECT COUNT(*) FROM assessment_item_scores WHERE scoring_run_id = ? AND outcome IN ('correct','incorrect','unanswered','manually_graded')",
            [$run->getId()->toBinary()],
        );

        $summary = $open->summary($assessmentFilter);
        self::assertSame(1, $summary['students']);
        self::assertSame($scored, $summary['items']);
        self::assertSame($summary['items'], $summary['correct'] + $summary['incorrect'] + $summary['unanswered']);
        self::assertFalse($summary['suppressed']);

        $ranking = $open->ranking($assessmentFilter, 'province');
        self::assertCount(1, $ranking);
        self::assertNull($ranking[0]['id']);
        self::assertSame('Konum bilinmiyor', $ranking[0]['name']);
        $tree = $open->unitTree($assessmentFilter);
        self::assertNotSame([], $tree);
        self::assertSame($scored, array_sum(array_map(static fn (array $u): int => $u['items'], $tree)));

        $private = $this->query(5);
        $hidden = $private->summary($assessmentFilter);
        self::assertSame(1, $hidden['students']);
        self::assertTrue($hidden['suppressed']);
        self::assertSame(0, $hidden['items']);
        self::assertNull($hidden['percent']);
        foreach ($private->unitTree($assessmentFilter) as $unit) {
            self::assertTrue($unit['suppressed']);
            self::assertNull($unit['percent']);
        }
        self::assertSame([], $private->weakOutcomes($assessmentFilter));

        $other = new NationalReportFilter(assessmentId: Uuid::v7());
        self::assertSame(0, $open->summary($other)['students']);
        $future = new NationalReportFilter(assessmentId: $attempt->getAssessment()->getId(), from: new \DateTimeImmutable('+1 day'));
        self::assertSame(0, $open->summary($future)['students'], 'Date filter applies.');
    }

    private function query(int $minStudents): NationalReportQuery
    {
        return new NationalReportQuery($this->connection(), $minStudents);
    }

    private function connection(): Connection
    {
        $connection = static::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
