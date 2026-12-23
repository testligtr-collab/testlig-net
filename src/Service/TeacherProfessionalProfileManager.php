<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\TeacherProfessionalProfileRequest;
use App\Entity\Location;
use App\Entity\Subject;
use App\Entity\TeacherProfessionalProfile;
use App\Entity\User;
use App\Enum\ExamTarget;
use App\Enum\GradeLevel;
use App\Enum\SubjectStatus;
use App\Enum\TeachingKind;
use App\Enum\UserRole;
use App\Exception\TeacherProfessionalProfileException;
use App\Repository\LocationRepository;
use App\Repository\SubjectRepository;
use App\Repository\TeacherProfessionalProfileRepository;
use App\School\SchoolChoice;
use App\School\SchoolListException;
use App\School\TeacherSubjectSelection;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Psr\Clock\ClockInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Saves the signed-in teacher's own subject and grades.
 *
 * Does not approve applications, grant roles, or create institution memberships.
 */
final class TeacherProfessionalProfileManager
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TeacherProfessionalProfileRepository $profiles,
        private readonly LocationRepository $locations,
        private readonly FreshUserLoader $freshUsers,
        private readonly ActiveVerifiedUserPolicy $activeVerifiedUsers,
        private readonly RoleHierarchyInterface $roleHierarchy,
        private readonly ClockInterface $clock,
        private readonly SchoolChoice $schoolChoice,
        private readonly TeacherSubjectSelection $subjectSelection,
        private readonly SubjectRepository $subjects,
    ) {
    }

    public function needsFirstLogin(User $user): bool
    {
        return $this->schoolChoice->teacherNeedsSchool($user, $this->findForUser($user));
    }

    /**
     * @return list<Subject>
     */
    public function selectedSubjects(?TeacherProfessionalProfile $profile): array
    {
        return $this->subjectSelection->forProfile($profile);
    }

    /**
     * Saves the teacher first-login / professional profile form: school or suggestion,
     * teaching kind, subjects, taught grades and exam targets.
     *
     * @param array<string, mixed> $input
     */
    public function saveFirstLogin(User $actor, array $input): TeacherProfessionalProfile
    {
        $kindValue = $input['teaching_kind'] ?? null;
        $kind = \is_string($kindValue) ? TeachingKind::tryFrom($kindValue) : null;
        if (!$kind instanceof TeachingKind) {
            throw TeacherProfessionalProfileException::invalidInput('Sınıf öğretmeni ya da branş öğretmeni seçin.');
        }

        if ($this->locations->hasActiveSchoolChain()) {
            try {
                $choice = $this->schoolChoice->resolve($input);
            } catch (SchoolListException $exception) {
                throw TeacherProfessionalProfileException::invalidInput($exception->getMessage());
            }
        } else {
            $choice = ['school' => $this->findForUser($actor)?->getSchoolLocation(), 'suggestion' => null];
        }

        $active = [];
        foreach ($this->subjects->findActiveOrdered() as $subject) {
            $active[$subject->getId()->toRfc4122()] = $subject;
        }

        $selected = [];
        $subjectInput = $input['subjects'] ?? [];
        if (\is_array($subjectInput)) {
            foreach ($subjectInput as $id) {
                if (\is_string($id) && isset($active[$id])) {
                    $selected[$id] = $active[$id];
                } elseif (\is_string($id) && '' !== $id) {
                    throw TeacherProfessionalProfileException::invalidSubject();
                }
            }
        }
        $selected = array_values($selected);

        $existing = $this->findForUser($actor);
        if (TeachingKind::Sinif === $kind && [] === $selected) {
            if ($existing instanceof TeacherProfessionalProfile) {
                $selected = [$existing->getSubject()];
            } else {
                foreach ($active as $subject) {
                    if (str_contains(mb_strtolower($subject->getName(), 'UTF-8'), 'sınıf öğretmen')) {
                        $selected = [$subject];
                        break;
                    }
                }
                if ([] === $selected && [] !== $active) {
                    $selected = [array_values($active)[0]];
                }
            }
        }
        if ([] === $selected) {
            throw TeacherProfessionalProfileException::invalidSubject();
        }

        $grades = [];
        $gradeInput = $input['grade_levels'] ?? [];
        if (\is_array($gradeInput)) {
            foreach ($gradeInput as $value) {
                $grade = \is_string($value) && ctype_digit($value) ? GradeLevel::tryFrom((int) $value) : null;
                if (!$grade instanceof GradeLevel) {
                    throw TeacherProfessionalProfileException::invalidGrades();
                }
                $allowed = TeachingKind::Sinif === $kind ? $grade->value <= 4 : $grade->value >= 5;
                if (!$allowed) {
                    throw TeacherProfessionalProfileException::invalidInput(TeachingKind::Sinif === $kind
                        ? 'Sınıf öğretmeni 1–4. sınıflardan seçim yapar.'
                        : 'Branş öğretmeni 5–12. sınıflardan seçim yapar.');
                }
                $grades[$grade->value] = $grade;
            }
        }
        if ([] === $grades) {
            throw TeacherProfessionalProfileException::invalidGrades();
        }
        ksort($grades);

        $targets = [];
        $targetInput = TeachingKind::Brans === $kind ? ($input['exam_targets'] ?? []) : [];
        if (\is_array($targetInput)) {
            foreach ($targetInput as $value) {
                $target = \is_string($value) ? ExamTarget::tryFrom($value) : null;
                if (!$target instanceof ExamTarget) {
                    throw TeacherProfessionalProfileException::invalidInput('Sınav hedefi LGS, TYT veya AYT olmalı.');
                }
                $targets[$target->value] = $target;
            }
        }

        $primary = $selected[0];
        try {
            return $this->em->wrapInTransaction(function () use ($actor, $primary, $selected, $grades, $choice, $kind, $targets): TeacherProfessionalProfile {
                $lockedActor = $this->freshUsers->findFreshLockedUser($actor->getId(), LockMode::PESSIMISTIC_WRITE);
                if (!$lockedActor instanceof User || !$this->canMaintainProfile($lockedActor)) {
                    throw TeacherProfessionalProfileException::unauthorized();
                }
                $subject = $this->lockSubject($primary->getId());
                if (!$subject instanceof Subject || (SubjectStatus::Active !== $subject->getStatus() && TeachingKind::Brans === $kind)) {
                    throw TeacherProfessionalProfileException::invalidSubject();
                }

                $profile = $this->lockProfileForUser($lockedActor);
                $now = \DateTimeImmutable::createFromInterface($this->clock->now());
                $school = $choice['school'];
                if (!$profile instanceof TeacherProfessionalProfile) {
                    $profile = TeacherProfessionalProfile::create($lockedActor, $subject, array_values($grades), $now, $school);
                    $this->em->persist($profile);
                    $this->em->flush();
                } else {
                    $profile->apply($subject, array_values($grades), $school, $now);
                }
                $profile->applyTeachingDetails($kind, array_values($targets), $now);
                if (null !== $choice['suggestion']) {
                    $this->schoolChoice->storeSuggestion($lockedActor, $choice['suggestion'], $now);
                }
                $this->subjectSelection->replace($profile, $selected);
                $this->em->flush();

                return $profile;
            });
        } catch (TeacherProfessionalProfileException $exception) {
            throw $exception;
        } catch (UniqueConstraintViolationException|DeadlockException|LockWaitTimeoutException) {
            throw TeacherProfessionalProfileException::conflict();
        }
    }

    public function markTeachingKind(TeacherProfessionalProfile $profile, TeachingKind $kind): void
    {
        $profile->applyTeachingDetails($kind, $profile->getExamTargets(), \DateTimeImmutable::createFromInterface($this->clock->now()));
        $this->em->flush();
    }

    public function findForUser(User $user): ?TeacherProfessionalProfile
    {
        return $this->profiles->findOneByUser($user);
    }

    public function hasActiveSchoolChain(): bool
    {
        return $this->locations->hasActiveSchoolChain();
    }

    public function save(User $actor, TeacherProfessionalProfileRequest $request): TeacherProfessionalProfile
    {
        $subject = $request->subject;
        if (!$subject instanceof Subject) {
            throw TeacherProfessionalProfileException::invalidSubject();
        }
        $gradeLevels = $this->uniqueGrades($request->gradeLevels);
        $subjectId = $subject->getId();

        try {
            return $this->em->wrapInTransaction(function () use ($actor, $request, $subjectId, $gradeLevels): TeacherProfessionalProfile {
                $lockedActor = $this->freshUsers->findFreshLockedUser($actor->getId(), LockMode::PESSIMISTIC_WRITE);
                if (!$lockedActor instanceof User || !$this->canMaintainProfile($lockedActor)) {
                    throw TeacherProfessionalProfileException::unauthorized();
                }

                $subject = $this->lockSubject($subjectId);
                if (!$subject instanceof Subject || SubjectStatus::Active !== $subject->getStatus()) {
                    throw TeacherProfessionalProfileException::invalidSubject();
                }

                $profile = $this->lockProfileForUser($lockedActor);
                $school = $this->resolveSchool($request, $profile);
                $now = \DateTimeImmutable::createFromInterface($this->clock->now());
                if (!$profile instanceof TeacherProfessionalProfile) {
                    $profile = TeacherProfessionalProfile::create($lockedActor, $subject, $gradeLevels, $now, $school);
                    $this->em->persist($profile);
                } else {
                    $profile->apply($subject, $gradeLevels, $school, $now);
                }
                $this->em->flush();

                return $profile;
            });
        } catch (TeacherProfessionalProfileException $exception) {
            throw $exception;
        } catch (UniqueConstraintViolationException|DeadlockException|LockWaitTimeoutException) {
            throw TeacherProfessionalProfileException::conflict();
        }
    }

    private function resolveSchool(TeacherProfessionalProfileRequest $request, ?TeacherProfessionalProfile $profile): ?Location
    {
        if (!$this->locations->hasActiveSchoolChain()) {
            return $profile?->getSchoolLocation();
        }

        $provinceId = $this->requiredUuid($request->provinceId);
        $districtId = $this->requiredUuid($request->districtId);
        $schoolId = $this->requiredUuid($request->schoolId);
        $ids = [$provinceId->toRfc4122() => $provinceId, $districtId->toRfc4122() => $districtId, $schoolId->toRfc4122() => $schoolId];
        if (3 !== \count($ids)) {
            throw TeacherProfessionalProfileException::invalidLocation();
        }
        $ordered = array_values($ids);
        usort($ordered, static fn (Uuid $left, Uuid $right): int => strcmp($left->toRfc4122(), $right->toRfc4122()));
        foreach ($ordered as $id) {
            if (!$this->lockLocation($id) instanceof Location) {
                throw TeacherProfessionalProfileException::invalidLocation();
            }
        }
        $school = $this->locations->findActiveChain($schoolId, $districtId, $provinceId);
        if (!$school instanceof Location) {
            throw TeacherProfessionalProfileException::invalidLocation();
        }

        return $school;
    }

    private function requiredUuid(?string $value): Uuid
    {
        if (null === $value || '' === trim($value) || !Uuid::isValid($value)) {
            throw TeacherProfessionalProfileException::invalidLocation();
        }

        return Uuid::fromString($value);
    }

    private function canMaintainProfile(User $user): bool
    {
        if (!$this->activeVerifiedUsers->isActiveAndVerified($user)) {
            return false;
        }

        return \in_array(UserRole::Teacher->value, $this->roleHierarchy->getReachableRoleNames($user->getRoles()), true);
    }

    /**
     * @param array<array-key, mixed> $gradeLevels
     *
     * @return list<GradeLevel>
     */
    private function uniqueGrades(array $gradeLevels): array
    {
        $unique = [];
        foreach ($gradeLevels as $gradeLevel) {
            if (!$gradeLevel instanceof GradeLevel) {
                throw TeacherProfessionalProfileException::invalidGrades();
            }
            $unique[$gradeLevel->value] = $gradeLevel;
        }
        if ([] === $unique) {
            throw TeacherProfessionalProfileException::invalidGrades();
        }
        ksort($unique);

        return array_values($unique);
    }

    private function lockSubject(Uuid $id): ?Subject
    {
        $query = $this->em->createQueryBuilder()
            ->select('s')
            ->from(Subject::class, 's')
            ->andWhere('s.id = :id')
            ->setParameter('id', $id, 'uuid')
            ->getQuery();
        $query->setLockMode(LockMode::PESSIMISTIC_WRITE);
        $query->setHint(Query::HINT_REFRESH, true);
        $result = $query->getOneOrNullResult();

        return $result instanceof Subject ? $result : null;
    }

    private function lockLocation(Uuid $id): ?Location
    {
        $query = $this->em->createQueryBuilder()
            ->select('location')
            ->from(Location::class, 'location')
            ->andWhere('location.id = :id')
            ->setParameter('id', $id, 'uuid')
            ->getQuery();
        $query->setLockMode(LockMode::PESSIMISTIC_WRITE);
        $query->setHint(Query::HINT_REFRESH, true);
        $result = $query->getOneOrNullResult();

        return $result instanceof Location ? $result : null;
    }

    private function lockProfileForUser(User $user): ?TeacherProfessionalProfile
    {
        $query = $this->em->createQueryBuilder()
            ->select('p')
            ->from(TeacherProfessionalProfile::class, 'p')
            ->andWhere('IDENTITY(p.user) = :userId')
            ->setParameter('userId', $user->getId(), 'uuid')
            ->getQuery();
        $query->setLockMode(LockMode::PESSIMISTIC_WRITE);
        $query->setHint(Query::HINT_REFRESH, true);
        $result = $query->getOneOrNullResult();

        return $result instanceof TeacherProfessionalProfile ? $result : null;
    }
}
