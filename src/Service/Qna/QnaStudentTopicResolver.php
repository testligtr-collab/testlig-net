<?php

declare(strict_types=1);

namespace App\Service\Qna;

use App\Dto\QnaEligibleTopicItem;
use App\Dto\QnaResolvedTopicContext;
use App\Entity\Assessment;
use App\Entity\AssessmentRevision;
use App\Entity\CatalogSubject;
use App\Entity\CatalogTopic;
use App\Entity\CatalogUnit;
use App\Entity\Subject;
use App\Entity\User;
use App\Enum\AssessmentScope;
use App\Enum\AssessmentStatus;
use App\Enum\CatalogPublicationStatus;
use App\Enum\GradeLevel;
use App\Enum\LearningContentScope;
use App\Enum\LearningContentStatus;
use App\Enum\QnaQuestionScope;
use App\Enum\SubjectStatus;
use App\Enum\UserRole;
use App\Repository\CatalogSubjectRepository;
use App\Repository\CatalogTopicAssessmentRepository;
use App\Repository\CatalogTopicLessonRepository;
use App\Repository\CatalogTopicRepository;
use App\Repository\CatalogUnitRepository;
use App\Service\ActiveVerifiedUserPolicy;
use App\Service\LearningContentAccessGate;
use App\Service\StudentAssessmentPractice;
use App\Service\StudentProfileManager;

/**
 * Resolves and verifies which published catalog topics an active, verified student
 * may ask platform Q&A questions about, strictly on the server.
 *
 * Institution-scoped resources are excluded because V1 limits Q&A to platform scope.
 */
final class QnaStudentTopicResolver
{
    public function __construct(
        private readonly ActiveVerifiedUserPolicy $activeUsers,
        private readonly StudentProfileManager $profiles,
        private readonly CatalogSubjectRepository $subjects,
        private readonly CatalogUnitRepository $units,
        private readonly CatalogTopicRepository $topics,
        private readonly CatalogTopicLessonRepository $lessons,
        private readonly CatalogTopicAssessmentRepository $topicAssessments,
        private readonly LearningContentAccessGate $accessGate,
        private readonly StudentAssessmentPractice $assessmentPractice,
    ) {
    }

    public function resolveEligibleTopicForStudent(
        User $actor,
        string $subjectSlug,
        string $unitSlug,
        string $topicSlug,
    ): ?QnaResolvedTopicContext {
        $grade = $this->verifiedStudentGrade($actor);
        if (!$grade instanceof GradeLevel) {
            return null;
        }

        $subject = $this->subjects->findOneByGradeAndSlug($grade, trim($subjectSlug));
        if (!$subject instanceof CatalogSubject) {
            return null;
        }
        $unit = $this->units->findOneBySubjectAndSlug($subject, trim($unitSlug));
        if (!$unit instanceof CatalogUnit) {
            return null;
        }
        $topic = $this->topics->findOneByUnitAndSlug($unit, trim($topicSlug));
        if (!$topic instanceof CatalogTopic) {
            return null;
        }

        return $this->verifyLoadedTopic($actor, $grade, $subject, $unit, $topic);
    }

    /**
     * Resolves a "subjectSlug/unitSlug/topicSlug" form selection strictly on the server.
     */
    public function resolveByTopicKey(User $actor, string $topicKey): ?QnaResolvedTopicContext
    {
        $parts = explode('/', trim($topicKey));
        if (3 !== \count($parts)) {
            return null;
        }

        return $this->resolveEligibleTopicForStudent($actor, $parts[0], $parts[1], $parts[2]);
    }

    /**
     * @return list<QnaEligibleTopicItem>
     */
    public function listEligibleTopicsForStudent(User $actor): array
    {
        $grade = $this->verifiedStudentGrade($actor);
        if (!$grade instanceof GradeLevel) {
            return [];
        }

        $items = [];
        foreach ($this->subjects->findPublishedByGrade($grade) as $subject) {
            $canonical = $subject->getCanonicalSubject();
            if (!$canonical instanceof Subject
                || SubjectStatus::Active !== $canonical->getStatus()
            ) {
                continue;
            }
            foreach ($this->units->findPublishedBySubject($subject) as $unit) {
                foreach ($this->topics->findPublishedByUnit($unit) as $topic) {
                    if (null === $this->verifyLoadedTopic($actor, $grade, $subject, $unit, $topic)) {
                        continue;
                    }
                    $items[] = new QnaEligibleTopicItem(
                        \sprintf('%s/%s/%s', $subject->getSlug(), $unit->getSlug(), $topic->getSlug()),
                        $subject->getSlug(),
                        $subject->getName(),
                        $unit->getSlug(),
                        $unit->getName(),
                        $topic->getSlug(),
                        $topic->getName(),
                        \sprintf('%s · %s · %s', $subject->getName(), $unit->getName(), $topic->getName()),
                    );
                }
            }
        }

        return $items;
    }

    public function canStudentAskOnTopic(User $actor, string $subjectSlug, string $unitSlug, string $topicSlug): bool
    {
        return null !== $this->resolveEligibleTopicForStudent($actor, $subjectSlug, $unitSlug, $topicSlug);
    }

    private function verifiedStudentGrade(User $actor): ?GradeLevel
    {
        if (!$this->activeUsers->isActiveAndVerified($actor)) {
            return null;
        }
        if (!\in_array(UserRole::Student->value, $actor->getRoles(), true)) {
            return null;
        }
        $profile = $this->profiles->findForUser($actor);
        if (null === $profile || !$profile->isOnboardingCompleted()) {
            return null;
        }

        return $profile->getGradeLevel();
    }

    private function verifyLoadedTopic(
        User $actor,
        GradeLevel $grade,
        CatalogSubject $subject,
        CatalogUnit $unit,
        CatalogTopic $topic,
    ): ?QnaResolvedTopicContext {
        if (CatalogPublicationStatus::Published !== $subject->getStatus()
            || CatalogPublicationStatus::Published !== $unit->getStatus()
            || CatalogPublicationStatus::Published !== $topic->getStatus()
        ) {
            return null;
        }
        if ($subject->getGradeLevel() !== $grade) {
            return null;
        }
        if (!$unit->getSubject()->getId()->equals($subject->getId())
            || !$topic->getUnit()->getId()->equals($unit->getId())
        ) {
            return null;
        }

        $canonical = $subject->getCanonicalSubject();
        if (!$canonical instanceof Subject || SubjectStatus::Active !== $canonical->getStatus()) {
            return null;
        }

        if (!$this->hasPlatformAccessibleResource($actor, $topic, $subject, $canonical, $grade)) {
            return null;
        }

        return new QnaResolvedTopicContext(
            $topic,
            $unit,
            $subject,
            $canonical,
            $grade,
            QnaQuestionScope::Platform,
        );
    }

    private function hasPlatformAccessibleResource(
        User $actor,
        CatalogTopic $topic,
        CatalogSubject $catalogSubject,
        Subject $canonicalSubject,
        GradeLevel $grade,
    ): bool {
        foreach ($this->lessons->findPublishedOrderedByTopic($topic) as $lesson) {
            if (CatalogPublicationStatus::Published !== $lesson->getVisibilityStatus()) {
                continue;
            }
            $content = $lesson->getLearningContent();
            if (LearningContentScope::Platform !== $content->getScope() || null !== $content->getInstitution()) {
                continue;
            }
            if (LearningContentStatus::Published !== $content->getStatus()) {
                continue;
            }
            $revision = $content->getPublishedRevision();
            if (null === $revision || !$revision->isSealed()) {
                continue;
            }
            if ($this->accessGate->evaluate($content->getId(), $actor)->allowed) {
                return true;
            }
        }

        $candidates = [];
        $revisions = [];
        foreach ($this->topicAssessments->findPublishedOrderedByTopic($topic) as $placement) {
            if (CatalogPublicationStatus::Published !== $placement->getVisibilityStatus()) {
                continue;
            }
            $assessment = $placement->getAssessment();
            if (!$this->isPlatformPracticeEligible($assessment, $catalogSubject, $canonicalSubject, $grade)) {
                continue;
            }
            $revision = $assessment->getPublishedRevision();
            if (!$revision instanceof AssessmentRevision || !$revision->isSealed()) {
                continue;
            }
            $candidates[] = ['assessment' => $assessment, 'revision' => $revision];
            $revisions[] = $revision;
        }

        if ([] === $candidates) {
            return false;
        }

        $eligibleRevisions = $this->assessmentPractice->discoveryEligibilityByRevisionIds($revisions);
        foreach ($candidates as $candidate) {
            $revKey = $candidate['revision']->getId()->toRfc4122();
            if (!($eligibleRevisions[$revKey] ?? false)) {
                continue;
            }
            if ($this->assessmentPractice->isDiscoveryEntitlementGranted($actor, $candidate['assessment'])) {
                return true;
            }
        }

        return false;
    }

    private function isPlatformPracticeEligible(
        Assessment $assessment,
        CatalogSubject $catalogSubject,
        Subject $canonicalSubject,
        GradeLevel $grade,
    ): bool {
        if (AssessmentScope::Platform !== $assessment->getScope() || null !== $assessment->getInstitution()) {
            return false;
        }
        if (AssessmentStatus::Published !== $assessment->getStatus()) {
            return false;
        }
        if ($assessment->getGradeLevel() !== $grade || $catalogSubject->getGradeLevel() !== $grade) {
            return false;
        }
        $assessmentSubject = $assessment->getSubject();
        if (!$assessmentSubject instanceof Subject) {
            return false;
        }

        return $canonicalSubject->getId()->equals($assessmentSubject->getId());
    }
}
