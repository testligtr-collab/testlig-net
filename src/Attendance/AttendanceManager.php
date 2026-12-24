<?php

declare(strict_types=1);

namespace App\Attendance;

use App\Dto\SecurityAuditContext;
use App\Entity\AttendanceRecord;
use App\Entity\Classroom;
use App\Entity\ClassroomStudentEnrollment;
use App\Entity\Institution;
use App\Entity\User;
use App\Enum\AttendanceStatus;
use App\Enum\ClassroomStatus;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Enum\StudentEnrollmentStatus;
use App\Service\InvitationCodeDigestHasher;
use App\Service\SecurityAuditRecorder;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * M06 yoklama. Callers resolve the classroom with their own access check (teacher assignment
 * or institution leadership). Only actively enrolled students get a record; the day may not be
 * in the future and at most 60 days back, so old records stay as they were.
 */
final class AttendanceManager
{
    public const MAX_DAYS_BACK = 60;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly InvitationCodeDigestHasher $hasher,
        private readonly SecurityAuditRecorder $audit,
        private readonly ClockInterface $clock,
    ) {
    }

    public function day(string $raw): \DateTimeImmutable
    {
        $tz = new \DateTimeZone('Europe/Istanbul');
        $today = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($tz)->setTime(0, 0);
        $day = 1 === preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $raw, $tz) : false;
        if (false === $day || $day > $today || $day < $today->modify('-'.self::MAX_DAYS_BACK.' days')) {
            return $today;
        }

        return $day;
    }

    /**
     * @return list<array{reference: string, name: string, status: ?AttendanceStatus}>
     */
    public function sheet(Classroom $classroom, \DateTimeImmutable $day): array
    {
        $existing = [];
        foreach ($this->recordsFor($classroom, $day) as $record) {
            $existing[$record->getStudent()->getId()->toRfc4122()] = $record->getStatus();
        }
        $rows = [];
        foreach ($this->activeEnrollments($classroom) as $enrollment) {
            $user = $enrollment->getStudentMembership()->getUser();
            $rows[] = [
                'reference' => $this->hasher->workspaceReference('student_enrollment', $enrollment->getId()),
                'name' => trim($user->getFirstName().' '.$user->getLastName()),
                'status' => $existing[$user->getId()->toRfc4122()] ?? null,
            ];
        }
        usort($rows, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return $rows;
    }

    /**
     * @param array<string, string> $statuses enrollment reference => status value
     */
    public function save(User $actor, Classroom $classroom, \DateTimeImmutable $day, array $statuses): int
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $existing = [];
        foreach ($this->recordsFor($classroom, $day) as $record) {
            $existing[$record->getStudent()->getId()->toRfc4122()] = $record;
        }
        $saved = 0;
        foreach ($this->activeEnrollments($classroom) as $enrollment) {
            $reference = $this->hasher->workspaceReference('student_enrollment', $enrollment->getId());
            $status = AttendanceStatus::tryFrom($statuses[$reference] ?? '');
            if (null === $status) {
                continue;
            }
            $student = $enrollment->getStudentMembership()->getUser();
            $record = $existing[$student->getId()->toRfc4122()] ?? null;
            if ($record instanceof AttendanceRecord) {
                $record->change($status, $actor, $now);
            } else {
                $this->entityManager->persist(new AttendanceRecord($classroom, $student, $day, $status, $actor, $now));
            }
            ++$saved;
        }
        if ($saved > 0) {
            $this->audit->record(new SecurityAuditContext(
                action: SecurityAuditAction::AttendanceRecorded,
                actorType: SecurityAuditActorType::User,
                outcome: SecurityAuditOutcome::Success,
                actorUser: $actor,
                metadata: [
                    'source' => 'attendance_manager',
                    'reason_code' => 'attendance_save',
                    'institution_id' => $classroom->getInstitution()->getId()->toRfc4122(),
                    'classroom_id' => $classroom->getId()->toRfc4122(),
                ],
                captureRequestHashes: false,
            ), false);
            $this->entityManager->flush();
        }

        return $saved;
    }

    /**
     * @return array{records: list<AttendanceRecord>, absent: int, late: int, excused: int}
     */
    public function forStudent(User $student): array
    {
        /** @var list<AttendanceRecord> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('r', 'c')
            ->from(AttendanceRecord::class, 'r')
            ->innerJoin('r.classroom', 'c')
            ->andWhere('r.student = :s')->setParameter('s', $student->getId(), 'uuid')
            ->orderBy('r.attendedOn', 'DESC')
            ->setMaxResults(200)
            ->getQuery()
            ->getResult();
        $count = static fn (AttendanceStatus $s): int => \count(array_filter($rows, static fn (AttendanceRecord $r): bool => $r->getStatus() === $s));

        return [
            'records' => array_values(array_filter($rows, static fn (AttendanceRecord $r): bool => AttendanceStatus::Present !== $r->getStatus())),
            'absent' => $count(AttendanceStatus::Absent),
            'late' => $count(AttendanceStatus::Late),
            'excused' => $count(AttendanceStatus::Excused),
        ];
    }

    public function institutionClassroom(Institution $institution, string $reference): ?Classroom
    {
        /** @var list<Classroom> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Classroom::class, 'c')
            ->andWhere('c.institution = :i')->setParameter('i', $institution->getId(), 'uuid')
            ->andWhere('c.status = :s')->setParameter('s', ClassroomStatus::Active)
            ->getQuery()
            ->getResult();
        foreach ($rows as $classroom) {
            if (hash_equals($this->hasher->workspaceReference('classroom', $classroom->getId()), strtolower($reference))) {
                return $classroom;
            }
        }

        return null;
    }

    /**
     * @return list<AttendanceRecord>
     */
    private function recordsFor(Classroom $classroom, \DateTimeImmutable $day): array
    {
        /** @var list<AttendanceRecord> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('r', 's')
            ->from(AttendanceRecord::class, 'r')
            ->innerJoin('r.student', 's')
            ->andWhere('r.classroom = :c')->setParameter('c', $classroom->getId(), 'uuid')
            ->andWhere('r.attendedOn = :d')->setParameter('d', $day->format('Y-m-d'))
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
            ->select('e', 'm', 'u')
            ->from(ClassroomStudentEnrollment::class, 'e')
            ->innerJoin('e.studentMembership', 'm')
            ->innerJoin('m.user', 'u')
            ->andWhere('e.classroom = :c')->setParameter('c', $classroom->getId(), 'uuid')
            ->andWhere('e.status = :s')->setParameter('s', StudentEnrollmentStatus::Active)
            ->getQuery()
            ->getResult();

        return $rows;
    }
}
