<?php

declare(strict_types=1);

namespace App\Assessment\Release;

use App\Entity\AssessmentAttempt;
use App\Enum\AssessmentDeliveryAudienceType;
use App\Enum\ResultReleasePolicy;
use App\Repository\AssessmentResultReleaseRepository;

/**
 * M13 elle sonuç yayını: a class-assigned test whose revision says "manual" shows its result to the student only
 * after an owner/manager released it (an active Released AssessmentResultRelease). Tests with the
 * immediate policy are unaffected.
 */
final class ResultVisibility
{
    /** @var array<string, bool> */
    private array $cache = [];

    public function __construct(private readonly AssessmentResultReleaseRepository $releases)
    {
    }

    public function isWithheld(AssessmentAttempt $attempt): bool
    {
        // Kendi kendine alıştırma (platform pratik) her zaman hemen sonuç gösterir; yalnız sınıfa atanmış
        // testler elle yayınlanabilir.
        if (AssessmentDeliveryAudienceType::Classroom !== $attempt->getDelivery()->getAudienceType()
            || ResultReleasePolicy::Manual !== $attempt->getAssessmentRevision()->getResultReleasePolicy()
        ) {
            return false;
        }
        $key = $attempt->getId()->toRfc4122();

        return $this->cache[$key] ??= null === $this->releases->findActiveReleasedForAttempt($attempt->getId());
    }

    public function forget(): void
    {
        $this->cache = [];
    }
}
