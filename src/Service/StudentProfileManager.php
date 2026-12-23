<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\StudentProfileRequest;
use App\Entity\Location;
use App\Entity\StudentProfile;
use App\Entity\User;
use App\Enum\GradeLevel;
use App\Enum\UserRole;
use App\Exception\StudentProfileException;
use App\FeatureFlag\FeatureFlag;
use App\FeatureFlag\FeatureFlags;
use App\Repository\StudentProfileRepository;
use App\School\SchoolChoice;
use App\School\SchoolListException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Psr\Clock\ClockInterface;

/**
 * Owns student profile create/update and onboarding completion invariants.
 */
final class StudentProfileManager
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly StudentProfileRepository $profiles,
        private readonly FreshUserLoader $freshUsers,
        private readonly ClockInterface $clock,
        private readonly SchoolChoice $schoolChoice,
        private readonly FeatureFlags $featureFlags,
    ) {
    }

    /**
     * First-login school selection is still needed when the profile is incomplete, or when an
     * older profile has neither a school from the list nor a school suggestion.
     */
    public function needsSchoolSelection(User $user): bool
    {
        $profile = $this->findForUser($user);
        if (!$profile instanceof StudentProfile || !$profile->isOnboardingCompleted()) {
            return true;
        }

        return $this->schoolChoice->studentNeedsSchool($user, $profile);
    }

    public function isGradeSelectable(GradeLevel $grade, ?GradeLevel $current = null): bool
    {
        if ($grade->value < 9 || $this->featureFlags->isEnabled(FeatureFlag::HighSchool)) {
            return true;
        }

        return $current === $grade;
    }

    /**
     * Saves grade and school (or a school suggestion) from the first-login screen.
     *
     * @param array<string, mixed> $input
     */
    public function completeSchoolOnboarding(User $actor, ?GradeLevel $gradeLevel, array $input): StudentProfile
    {
        $this->assertStudent($actor);
        if (!$gradeLevel instanceof GradeLevel) {
            throw StudentProfileException::invalidInput('Sınıf seviyesi zorunludur.');
        }
        $existing = $this->findForUser($actor);
        if (!$this->isGradeSelectable($gradeLevel, $existing?->getGradeLevel())) {
            throw StudentProfileException::invalidInput('Lise (9–12) sınıfları yakında açılacak.');
        }

        $schoolRequired = $this->schoolChoice->catalogOpen();
        if ($schoolRequired) {
            try {
                $choice = $this->schoolChoice->resolve($input);
            } catch (SchoolListException $exception) {
                throw StudentProfileException::invalidInput($exception->getMessage());
            }
        } else {
            $choice = ['school' => null, 'suggestion' => null];
        }

        try {
            return $this->em->wrapInTransaction(function () use ($actor, $gradeLevel, $choice): StudentProfile {
                $lockedActor = $this->freshUsers->findFreshLockedUser($actor->getId(), LockMode::PESSIMISTIC_WRITE);
                if (!$lockedActor instanceof User) {
                    throw StudentProfileException::unauthorized();
                }
                $this->assertStudent($lockedActor);

                $profile = $this->lockProfileForUser($lockedActor);
                $now = $this->clock->now();
                if (!$profile instanceof StudentProfile) {
                    $profile = StudentProfile::createForStudent($lockedActor, $gradeLevel, $now);
                    $this->em->persist($profile);
                }

                $profile->applyProfileDetails(
                    gradeLevel: $gradeLevel,
                    schoolName: $profile->getSchoolName(),
                    city: $profile->getCity(),
                    learningGoal: $profile->getLearningGoal(),
                    now: $now,
                    markOnboardingComplete: true,
                );

                if ($choice['school'] instanceof Location) {
                    $profile->linkSchoolLocation($choice['school'], $now);
                } elseif (null !== $choice['suggestion']) {
                    $profile->linkSchoolLocation(null, $now);
                    $this->schoolChoice->storeSuggestion($lockedActor, $choice['suggestion'], $now);
                }

                $this->em->flush();

                return $profile;
            });
        } catch (UniqueConstraintViolationException) {
            throw StudentProfileException::conflict();
        }
    }

    public function findForUser(User $user): ?StudentProfile
    {
        return $this->profiles->findOneByUser($user);
    }

    public function isOnboardingCompleted(User $user): bool
    {
        $profile = $this->findForUser($user);

        return $profile instanceof StudentProfile && $profile->isOnboardingCompleted();
    }

    /**
     * Completes first-login onboarding for the acting student (idempotent on re-submit).
     */
    public function completeOnboarding(User $actor, StudentProfileRequest $request): StudentProfile
    {
        $this->assertStudent($actor);
        $gradeLevel = $this->requireGradeLevel($request);

        try {
            return $this->em->wrapInTransaction(function () use ($actor, $request, $gradeLevel): StudentProfile {
                $lockedActor = $this->freshUsers->findFreshLockedUser($actor->getId(), LockMode::PESSIMISTIC_WRITE);
                if (!$lockedActor instanceof User) {
                    throw StudentProfileException::unauthorized();
                }
                $this->assertStudent($lockedActor);

                $profile = $this->lockProfileForUser($lockedActor);
                $now = $this->clock->now();

                if (!$profile instanceof StudentProfile) {
                    $profile = StudentProfile::createForStudent($lockedActor, $gradeLevel, $now);
                    $this->em->persist($profile);
                }

                $profile->applyProfileDetails(
                    gradeLevel: $gradeLevel,
                    schoolName: $request->schoolName,
                    city: $request->city,
                    learningGoal: $request->learningGoal,
                    now: $now,
                    markOnboardingComplete: true,
                );

                $this->em->flush();

                return $profile;
            });
        } catch (UniqueConstraintViolationException) {
            throw StudentProfileException::conflict();
        }
    }

    /**
     * Updates an already-onboarded student's own profile.
     */
    public function updateProfile(User $actor, StudentProfileRequest $request): StudentProfile
    {
        $this->assertStudent($actor);
        $gradeLevel = $this->requireGradeLevel($request);
        if (!$this->isGradeSelectable($gradeLevel, $this->findForUser($actor)?->getGradeLevel())) {
            throw StudentProfileException::invalidInput('Lise (9–12) sınıfları yakında açılacak.');
        }

        return $this->em->wrapInTransaction(function () use ($actor, $request, $gradeLevel): StudentProfile {
            $lockedActor = $this->freshUsers->findFreshLockedUser($actor->getId(), LockMode::PESSIMISTIC_WRITE);
            if (!$lockedActor instanceof User) {
                throw StudentProfileException::unauthorized();
            }
            $this->assertStudent($lockedActor);

            $profile = $this->lockProfileForUser($lockedActor);
            if (!$profile instanceof StudentProfile || !$profile->isOnboardingCompleted()) {
                throw StudentProfileException::notFound();
            }

            $profile->applyProfileDetails(
                gradeLevel: $gradeLevel,
                schoolName: $request->schoolName,
                city: $request->city,
                learningGoal: $request->learningGoal,
                now: $this->clock->now(),
                markOnboardingComplete: false,
            );

            $this->em->flush();

            return $profile;
        });
    }

    private function requireGradeLevel(StudentProfileRequest $request): GradeLevel
    {
        if (!$request->gradeLevel instanceof GradeLevel) {
            throw StudentProfileException::invalidInput('Sınıf seviyesi zorunludur.');
        }

        return $request->gradeLevel;
    }

    private function assertStudent(User $user): void
    {
        if (!\in_array(UserRole::Student->value, $user->getRoles(), true)) {
            throw StudentProfileException::notStudent();
        }
    }

    private function lockProfileForUser(User $user): ?StudentProfile
    {
        $query = $this->em->createQueryBuilder()
            ->select('p')
            ->from(StudentProfile::class, 'p')
            ->andWhere('IDENTITY(p.user) = :userId')
            ->setParameter('userId', $user->getId(), 'uuid')
            ->getQuery();
        $query->setLockMode(LockMode::PESSIMISTIC_WRITE);
        $query->setHint(Query::HINT_REFRESH, true);

        $result = $query->getOneOrNullResult();

        return $result instanceof StudentProfile ? $result : null;
    }
}
