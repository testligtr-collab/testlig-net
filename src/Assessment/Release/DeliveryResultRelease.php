<?php

declare(strict_types=1);

namespace App\Assessment\Release;

use App\Entity\AssessmentAttempt;
use App\Entity\AssessmentDelivery;
use App\Entity\AssessmentResultRelease;
use App\Entity\AssessmentScoringRun;
use App\Entity\User;
use App\Enum\AssessmentAttemptStatus;
use App\Enum\AssessmentDeliveryAudienceType;
use App\Enum\ResultReleasePolicy;
use App\Enum\ScoringRunStatus;
use App\Exception\AssessmentScoringException;
use App\Repository\AssessmentResultReleaseRepository;
use App\Repository\AssessmentScoringRunRepository;
use App\Service\AssessmentResultReleaseManager;
use Doctrine\ORM\EntityManagerInterface;

/**
 * M13 elle sonuç yayını for one class assignment: release (or withdraw) every finished, fully scored
 * attempt at once. Authorization stays in {@see AssessmentResultReleaseManager} (institution owner
 * or manager, or the SuperAdmin); a teacher is refused there.
 */
final class DeliveryResultRelease
{
    public const RELEASE_REASON = 'delivery_bulk_release';
    public const WITHDRAW_REASON = 'delivery_bulk_withdraw';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly AssessmentScoringRunRepository $runs,
        private readonly AssessmentResultReleaseRepository $releases,
        private readonly AssessmentResultReleaseManager $manager,
        private readonly ResultVisibility $visibility,
    ) {
    }

    public function isManual(AssessmentDelivery $delivery): bool
    {
        return AssessmentDeliveryAudienceType::Classroom === $delivery->getAudienceType()
            && ResultReleasePolicy::Manual === $delivery->getAssessmentPublication()->getAssessmentRevision()->getResultReleasePolicy();
    }

    /**
     * @return array{ready: int, released: int}
     */
    public function status(AssessmentDelivery $delivery): array
    {
        $ready = 0;
        $released = 0;
        foreach ($this->finishedAttempts($delivery) as $attempt) {
            if (null !== $this->releases->findActiveReleasedForAttempt($attempt->getId())) {
                ++$released;
            } elseif ($this->completedRun($attempt) instanceof AssessmentScoringRun) {
                ++$ready;
            }
        }

        return ['ready' => $ready, 'released' => $released];
    }

    /**
     * @return int released attempts
     *
     * @throws AssessmentScoringException when the actor may not release results
     */
    public function releaseAll(User $actor, AssessmentDelivery $delivery): int
    {
        if (!$this->isManual($delivery)) {
            return 0;
        }
        $count = 0;
        foreach ($this->finishedAttempts($delivery) as $attempt) {
            if (null !== $this->releases->findActiveReleasedForAttempt($attempt->getId())) {
                continue;
            }
            $run = $this->completedRun($attempt);
            if (!$run instanceof AssessmentScoringRun) {
                continue;
            }
            $this->manager->release($run, $actor, self::RELEASE_REASON);
            ++$count;
        }
        $this->visibility->forget();

        return $count;
    }

    /**
     * @return int withdrawn attempts
     *
     * @throws AssessmentScoringException when the actor may not manage results
     */
    public function withdrawAll(User $actor, AssessmentDelivery $delivery): int
    {
        if (!$this->isManual($delivery)) {
            return 0;
        }
        $count = 0;
        foreach ($this->finishedAttempts($delivery) as $attempt) {
            $release = $this->releases->findActiveReleasedForAttempt($attempt->getId());
            if (!$release instanceof AssessmentResultRelease) {
                continue;
            }
            $this->manager->withdraw($release, $actor, self::WITHDRAW_REASON);
            ++$count;
        }
        $this->visibility->forget();

        return $count;
    }

    private function completedRun(AssessmentAttempt $attempt): ?AssessmentScoringRun
    {
        $run = $this->runs->findLatestForAttempt($attempt->getId());

        return $run instanceof AssessmentScoringRun && ScoringRunStatus::Completed === $run->getStatus() ? $run : null;
    }

    /**
     * @return list<AssessmentAttempt>
     */
    private function finishedAttempts(AssessmentDelivery $delivery): array
    {
        /** @var list<AssessmentAttempt> $attempts */
        $attempts = $this->entityManager->createQueryBuilder()
            ->select('a')
            ->from(AssessmentAttempt::class, 'a')
            ->where('a.delivery = :delivery')
            ->andWhere('a.status <> :inProgress')
            ->setParameter('delivery', $delivery->getId(), 'uuid')
            ->setParameter('inProgress', AssessmentAttemptStatus::InProgress)
            ->getQuery()
            ->getResult();

        return $attempts;
    }
}
