<?php

declare(strict_types=1);

namespace App\Tests\Assessment;

use App\Assessment\Release\DeliveryResultRelease;
use App\Assessment\Release\ResultVisibility;
use App\Entity\AssessmentDelivery;
use App\Enum\AssessmentScoringFailureReason;
use App\Enum\ResultReleasePolicy;
use App\Exception\AssessmentScoringException;
use App\Service\StudentPracticeResultReader;
use App\Tests\Support\AssessmentScoringTestFixtures;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\NativeClock;

/**
 * M13 elle sonuç yayını: a "manual" test hides the student's result until an owner/manager
 * releases it; a teacher cannot release; withdrawing hides it again.
 */
final class DeliveryResultReleaseTest extends KernelTestCase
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

    public function testManualTestShowsTheResultOnlyWhileReleased(): void
    {
        $this->fixtureReleasePolicy = ResultReleasePolicy::Manual;
        [$attempt, , $fx] = $this->submitAndScoreClassroomAttempt('drr1');
        $release = $this->service(DeliveryResultRelease::class);
        $reader = $this->service(StudentPracticeResultReader::class);
        $delivery = $this->em->find(AssessmentDelivery::class, $fx['delivery']->getId());
        self::assertInstanceOf(AssessmentDelivery::class, $delivery);
        $student = $this->reloadUser($fx['student']->getId());

        self::assertTrue($release->isManual($delivery));
        self::assertSame(['ready' => 1, 'released' => 0], $release->status($delivery));
        self::assertTrue($this->service(ResultVisibility::class)->isWithheld($attempt));
        self::assertNull($reader->read($student, $attempt), 'Hidden until released.');

        try {
            $release->releaseAll($this->reloadUser($fx['teacher']->getId()), $delivery);
            self::fail('A teacher may not release results.');
        } catch (AssessmentScoringException $e) {
            self::assertSame(AssessmentScoringFailureReason::Unauthorized, $e->getReason());
        }

        $this->resetDoctrineDelivery();
        $release = $this->service(DeliveryResultRelease::class);
        $reader = $this->service(StudentPracticeResultReader::class);
        $delivery = $this->em->find(AssessmentDelivery::class, $fx['delivery']->getId());
        self::assertInstanceOf(AssessmentDelivery::class, $delivery);
        self::assertSame(1, $release->releaseAll($this->reloadUser($fx['owner']->getId()), $delivery));
        self::assertSame(['ready' => 0, 'released' => 1], $release->status($delivery));
        self::assertSame(0, $release->releaseAll($this->reloadUser($fx['owner']->getId()), $delivery), 'Already released.');
        $attempt = $this->reloadAttempt($attempt->getId());
        self::assertNotNull($reader->read($this->reloadUser($fx['student']->getId()), $attempt));

        self::assertSame(1, $release->withdrawAll($this->reloadUser($fx['owner']->getId()), $delivery));
        self::assertTrue($this->service(ResultVisibility::class)->isWithheld($attempt));
        self::assertNull($reader->read($this->reloadUser($fx['student']->getId()), $attempt));
    }

    public function testImmediateTestIsNeverWithheld(): void
    {
        [$attempt, , $fx] = $this->submitAndScoreClassroomAttempt('drr2');
        $delivery = $this->em->find(AssessmentDelivery::class, $fx['delivery']->getId());
        self::assertInstanceOf(AssessmentDelivery::class, $delivery);
        self::assertFalse($this->service(DeliveryResultRelease::class)->isManual($delivery));
        self::assertFalse($this->service(ResultVisibility::class)->isWithheld($attempt));
        self::assertSame(0, $this->service(DeliveryResultRelease::class)->releaseAll($this->reloadUser($fx['owner']->getId()), $delivery));
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $class): object
    {
        $service = static::getContainer()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}
