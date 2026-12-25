<?php

declare(strict_types=1);

namespace App\Service\AcademicYear;

use App\Dto\SecurityAuditContext;
use App\Entity\AcademicYear;
use App\Entity\Classroom;
use App\Entity\ClassroomStudentEnrollment;
use App\Entity\Institution;
use App\Entity\StudentProfile;
use App\Entity\User;
use App\Enum\AcademicYearStatus;
use App\Enum\ClassroomStatus;
use App\Enum\GradeLevel;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Enum\StudentEnrollmentStatus;
use App\Exception\ClassroomException;
use App\Exception\ClassroomStudentEnrollmentException;
use App\Service\ClassroomManager;
use App\Service\ClassroomStudentEnrollmentManager;
use App\Service\InvitationCodeDigestHasher;
use App\Service\SecurityAuditRecorder;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * M03 yıl sonu geçişi: each active classroom of the current year gets a classroom one grade
 * higher in a planned next year, and its active students are enrolled there. Grade 12 classes
 * graduate (no new classroom). The source year is not changed; leadership activates the new
 * year themselves when school starts. A student's profile grade moves up only when it still
 * equals the old classroom's grade.
 */
final class YearEndPromotion
{
    public const REPEAT = 'tekrar';
    public const LEAVE = 'ayrildi';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClassroomManager $classrooms,
        private readonly ClassroomStudentEnrollmentManager $enrollments,
        private readonly InvitationCodeDigestHasher $hasher,
        private readonly SecurityAuditRecorder $audit,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @return list<array{reference: string, name: string, grade: int, students: int, target_name: ?string, target_grade: ?int, target_exists: bool, student_rows: list<array{reference: string, name: string}>}>
     */
    public function plan(AcademicYear $source, AcademicYear $target): array
    {
        $rows = [];
        foreach ($this->activeClassrooms($source) as $classroom) {
            $next = self::nextGrade($classroom->getGradeLevel());
            $targetName = null === $next ? null : self::nextName($classroom, $next);
            $enrollments = $this->activeEnrollments($classroom);
            $studentRows = [];
            foreach ($enrollments as $enrollment) {
                $user = $enrollment->getStudentMembership()->getUser();
                $studentRows[] = [
                    'reference' => $this->hasher->workspaceReference('student_enrollment', $enrollment->getId()),
                    'name' => trim($user->getFirstName().' '.$user->getLastName()),
                ];
            }
            usort($studentRows, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
            $rows[] = [
                'reference' => $this->hasher->workspaceReference('classroom', $classroom->getId()),
                'name' => $classroom->getName(),
                'grade' => $classroom->getGradeLevel()->value,
                'students' => \count($enrollments),
                'student_rows' => $studentRows,
                'target_name' => $targetName,
                'target_grade' => $next?->value,
                'target_exists' => null !== $targetName && null !== $this->findTarget($target, $next, $classroom->getSectionCode(), $targetName),
            ];
        }

        return $rows;
    }

    /**
     * @param list<string>          $references classrooms of the source year to carry over
     * @param array<string, string> $exceptions student enrollment reference => self::REPEAT (sınıf tekrarı:
     *                                          same grade in the new year) or self::LEAVE (not carried over)
     *
     * @return array{classrooms: int, students: int, skipped: int, graduated: int, repeated: int, left: int, failed_classrooms: list<string>}
     */
    public function apply(User $actor, Institution $institution, AcademicYear $source, AcademicYear $target, array $references, array $exceptions = []): array
    {
        if (!$source->getInstitution()->getId()->equals($institution->getId()) || !$target->getInstitution()->getId()->equals($institution->getId())) {
            throw new YearEndPromotionException('Dönemler bu kuruma ait değil.');
        }
        if (AcademicYearStatus::Active !== $source->getStatus() || AcademicYearStatus::Planned !== $target->getStatus()) {
            throw new YearEndPromotionException('Geçiş, aktif dönemden planlanmış bir sonraki döneme yapılır.');
        }
        $selected = array_flip($references);
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $result = ['classrooms' => 0, 'students' => 0, 'skipped' => 0, 'graduated' => 0, 'repeated' => 0, 'left' => 0, 'failed_classrooms' => []];

        foreach ($this->activeClassrooms($source) as $classroom) {
            if (!isset($selected[$this->hasher->workspaceReference('classroom', $classroom->getId())])) {
                continue;
            }
            $next = self::nextGrade($classroom->getGradeLevel());
            $promoted = [];
            $repeating = [];
            foreach ($this->activeEnrollments($classroom) as $enrollment) {
                $choice = $exceptions[$this->hasher->workspaceReference('student_enrollment', $enrollment->getId())] ?? null;
                if (self::LEAVE === $choice) {
                    ++$result['left'];
                } elseif (self::REPEAT === $choice) {
                    $repeating[] = $enrollment;
                } else {
                    $promoted[] = $enrollment;
                }
            }

            if ([] !== $repeating) {
                $same = $this->targetClassroom($actor, $target, $classroom, $classroom->getGradeLevel(), trim($classroom->getName()), $result);
                foreach ($repeating as $enrollment) {
                    if (null === $same) {
                        ++$result['skipped'];
                        continue;
                    }
                    try {
                        $this->enrollments->enroll($same, $actor, $enrollment->getStudentMembership(), 'year_end_promotion_repeat');
                        ++$result['repeated'];
                    } catch (ClassroomStudentEnrollmentException) {
                        ++$result['skipped'];
                    }
                }
            }

            if (null === $next) {
                $result['graduated'] += \count($promoted);
                continue;
            }
            if ([] === $promoted) {
                continue;
            }
            $newClassroom = $this->targetClassroom($actor, $target, $classroom, $next, self::nextName($classroom, $next), $result);
            if (null === $newClassroom) {
                $result['skipped'] += \count($promoted);
                continue;
            }
            foreach ($promoted as $enrollment) {
                $membership = $enrollment->getStudentMembership();
                try {
                    $this->enrollments->enroll($newClassroom, $actor, $membership, 'year_end_promotion');
                    ++$result['students'];
                } catch (ClassroomStudentEnrollmentException) {
                    ++$result['skipped'];
                    continue;
                }
                $profile = $this->entityManager->getRepository(StudentProfile::class)->findOneBy(['user' => $membership->getUser()]);
                if ($profile instanceof StudentProfile && $profile->getGradeLevel() === $classroom->getGradeLevel()) {
                    $profile->promoteGrade($next, $now);
                }
            }
        }

        $this->audit->record(new SecurityAuditContext(
            action: SecurityAuditAction::YearEndPromotionApplied,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $actor,
            metadata: [
                'source' => 'year_end_promotion',
                'reason_code' => 'year_end_promotion',
                'institution_id' => $institution->getId()->toRfc4122(),
                'academic_year_id' => $target->getId()->toRfc4122(),
                'created_classrooms' => $result['classrooms'],
                'moved_students' => $result['students'],
                'skipped_students' => $result['skipped'],
                'graduated_students' => $result['graduated'],
                'repeated_students' => $result['repeated'],
                'left_students' => $result['left'],
            ],
            captureRequestHashes: false,
        ), false);
        $this->entityManager->flush();

        return $result;
    }

    /**
     * The new-year classroom for a grade: an existing one with the same grade, section and name,
     * otherwise a new one. Failures are recorded and return null.
     *
     * @param array{classrooms: int, students: int, skipped: int, graduated: int, repeated: int, left: int, failed_classrooms: list<string>} $result
     */
    private function targetClassroom(User $actor, AcademicYear $target, Classroom $source, GradeLevel $grade, string $name, array &$result): ?Classroom
    {
        $existing = $this->findTarget($target, $grade, $source->getSectionCode(), $name);
        if ($existing instanceof Classroom) {
            return $existing;
        }
        try {
            $created = $this->classrooms->create($target, $actor, $name, $grade, 'year_end_promotion', $source->getSectionCode(), $source->getCapacity());
            ++$result['classrooms'];

            return $created;
        } catch (ClassroomException) {
            if (!\in_array($name, $result['failed_classrooms'], true)) {
                $result['failed_classrooms'][] = $name;
            }

            return null;
        }
    }

    public static function nextGrade(GradeLevel $grade): ?GradeLevel
    {
        return GradeLevel::tryFrom($grade->value + 1);
    }

    /**
     * "5-A" → "6-A", "5. sınıf A" → "6. sınıf A"; a name that does not start with the grade
     * becomes "<yeni sınıf>. sınıf <şube>".
     */
    public static function nextName(Classroom $classroom, GradeLevel $next): string
    {
        $name = trim($classroom->getName());
        $old = (string) $classroom->getGradeLevel()->value;
        if (1 === preg_match('/^'.$old.'(?!\d)/u', $name)) {
            return $next->value.substr($name, \strlen($old));
        }
        $section = $classroom->getSectionCode();

        return trim($next->value.'. sınıf '.($section ?? $name));
    }

    /**
     * @return list<Classroom>
     */
    private function activeClassrooms(AcademicYear $year): array
    {
        /** @var list<Classroom> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Classroom::class, 'c')
            ->andWhere('c.academicYear = :y')->setParameter('y', $year->getId(), 'uuid')
            ->andWhere('c.status = :s')->setParameter('s', ClassroomStatus::Active)
            ->orderBy('c.gradeLevel', 'ASC')
            ->addOrderBy('c.name', 'ASC')
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * @return list<ClassroomStudentEnrollment>
     */
    private function activeEnrollments(Classroom $classroom): array
    {
        /** @var list<ClassroomStudentEnrollment> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('e', 'm')
            ->from(ClassroomStudentEnrollment::class, 'e')
            ->innerJoin('e.studentMembership', 'm')
            ->andWhere('e.classroom = :c')->setParameter('c', $classroom->getId(), 'uuid')
            ->andWhere('e.status = :s')->setParameter('s', StudentEnrollmentStatus::Active)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    private function findTarget(AcademicYear $target, GradeLevel $grade, ?string $section, string $name): ?Classroom
    {
        foreach ($this->activeClassrooms($target) as $candidate) {
            if ($candidate->getGradeLevel() !== $grade) {
                continue;
            }
            if ((null !== $section && $candidate->getSectionCode() === $section) || mb_strtolower($candidate->getName()) === mb_strtolower($name)) {
                return $candidate;
            }
        }

        return null;
    }
}
