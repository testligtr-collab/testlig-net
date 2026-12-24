<?php

declare(strict_types=1);

namespace App\Calendar;

use App\Dto\SecurityAuditContext;
use App\Entity\Classroom;
use App\Entity\ClassroomStudentEnrollment;
use App\Entity\ClassroomTeacherAssignment;
use App\Entity\Institution;
use App\Entity\InstitutionEvent;
use App\Entity\InstitutionMembership;
use App\Entity\User;
use App\Enum\ClassroomStatus;
use App\Enum\InstitutionEventKind;
use App\Enum\InstitutionMembershipRole;
use App\Enum\InstitutionMembershipStatus;
use App\Enum\InstitutionStatus;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Enum\StudentEnrollmentStatus;
use App\Enum\TeacherAssignmentStatus;
use App\Service\InvitationCodeDigestHasher;
use App\Service\SecurityAuditRecorder;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Görev 89: institution leadership writes calendar events; students and teachers
 * read the institution-wide events plus the classrooms they belong to.
 */
final class InstitutionCalendarManager
{
    private const MONTHS = [
        1 => 'Ocak',
        2 => 'Şubat',
        3 => 'Mart',
        4 => 'Nisan',
        5 => 'Mayıs',
        6 => 'Haziran',
        7 => 'Temmuz',
        8 => 'Ağustos',
        9 => 'Eylül',
        10 => 'Ekim',
        11 => 'Kasım',
        12 => 'Aralık',
    ];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly InvitationCodeDigestHasher $hasher,
        private readonly SecurityAuditRecorder $audit,
        private readonly ClockInterface $clock,
    ) {
    }

    public function today(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now())
            ->setTimezone(new \DateTimeZone('Europe/Istanbul'))
            ->setTime(0, 0);
    }

    /**
     * @return list<array{reference: string, name: string}>
     */
    public function classroomChoices(Institution $institution): array
    {
        $out = [];
        foreach ($this->activeClassrooms($institution) as $classroom) {
            $out[] = [
                'reference' => $this->hasher->workspaceReference('classroom', $classroom->getId()),
                'name' => $classroom->getName(),
            ];
        }

        return $out;
    }

    public function create(
        User $author,
        Institution $institution,
        string $classroomReference,
        string $kind,
        string $title,
        string $description,
        string $startsOn,
        string $endsOn,
    ): InstitutionEvent {
        $kindCase = InstitutionEventKind::tryFrom($kind) ?? throw InstitutionCalendarException::because('Etkinlik türünü seç.');
        $title = trim((string) preg_replace('/\s+/u', ' ', $title));
        $description = trim(str_replace("\r\n", "\n", $description));
        if ('' === $title || mb_strlen($title) > InstitutionEvent::TITLE_MAX) {
            throw InstitutionCalendarException::because('Başlık boş olamaz ve en fazla '.InstitutionEvent::TITLE_MAX.' karakter olabilir.');
        }
        if (mb_strlen($description) > InstitutionEvent::DESCRIPTION_MAX) {
            throw InstitutionCalendarException::because('Açıklama en fazla '.InstitutionEvent::DESCRIPTION_MAX.' karakter olabilir.');
        }
        if (1 === preg_match('/[<>]/', $title.$description)) {
            throw InstitutionCalendarException::because('Başlık ve açıklama < veya > karakteri içeremez.');
        }
        $start = $this->parseDate($startsOn, 'Başlangıç tarihi geçersiz.');
        $end = '' === trim($endsOn) ? null : $this->parseDate($endsOn, 'Bitiş tarihi geçersiz.');
        if (null !== $end && $end < $start) {
            throw InstitutionCalendarException::because('Bitiş tarihi başlangıçtan önce olamaz.');
        }
        $limit = $this->today()->modify('+1 year');
        if ($start > $limit || (null !== $end && $end > $limit)) {
            throw InstitutionCalendarException::because('Tarih en çok 1 yıl ileri olabilir.');
        }
        $classroom = $this->classroomFromReference($institution, $classroomReference);
        $event = InstitutionEvent::schedule(
            $institution,
            $classroom,
            $author,
            $title,
            '' === $description ? null : $description,
            $start,
            $end,
            $kindCase,
            $this->clock->now(),
        );
        $this->entityManager->persist($event);
        $this->audit($author, SecurityAuditAction::InstitutionEventCreated, $institution, $classroom, 'institution_event_create');
        $this->entityManager->flush();

        return $event;
    }

    public function cancel(User $actor, Institution $institution, string $reference): void
    {
        $event = $this->eventForInstitution($institution, $reference);
        $event->cancel($this->clock->now());
        $this->audit($actor, SecurityAuditAction::InstitutionEventCancelled, $institution, $event->getClassroom(), 'institution_event_cancel');
        $this->entityManager->flush();
    }

    /**
     * Upcoming events by month, then the last 30 days.
     *
     * @return array{upcoming: list<array{label: string, events: list<array<string, mixed>>}>, past: list<array<string, mixed>>}
     */
    public function forLeadership(Institution $institution): array
    {
        $today = $this->today();
        $pastFrom = $today->modify('-30 days');
        $upcoming = [];
        $past = [];
        foreach ($this->eventsForInstitution($institution) as $event) {
            $row = $this->present($event, $today, true);
            if ($event->lastDay() >= $today) {
                $upcoming[] = $row;
            } elseif ($event->lastDay() >= $pastFrom) {
                $past[] = $row;
            }
        }

        return [
            'upcoming' => $this->groupByMonth($upcoming),
            'past' => $past,
        ];
    }

    /**
     * @return list<array{label: string, events: list<array<string, mixed>>}>
     */
    public function forStudent(User $user): array
    {
        return $this->groupByMonth($this->visibleFor($user, InstitutionMembershipRole::Student));
    }

    /**
     * @return list<array{label: string, events: list<array<string, mixed>>}>
     */
    public function forTeacher(User $user): array
    {
        return $this->groupByMonth($this->visibleFor($user, InstitutionMembershipRole::Teacher));
    }

    public function teacherMayRead(User $user): bool
    {
        return [] !== $this->memberships($user, InstitutionMembershipRole::Teacher);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function visibleFor(User $user, InstitutionMembershipRole $role): array
    {
        $today = $this->today();
        $horizon = $today->modify('+60 days');
        $visible = [];
        foreach ($this->memberships($user, $role) as $membership) {
            $classroomIds = InstitutionMembershipRole::Student === $role
                ? $this->studentClassroomIds($membership)
                : $this->teacherClassroomIds($membership);
            foreach ($this->eventsForInstitution($membership->getInstitution()) as $event) {
                if ($event->isCancelled()) {
                    continue;
                }
                if ($event->getStartsOn() > $horizon || $event->lastDay() < $today) {
                    continue;
                }
                $classroom = $event->getClassroom();
                if (null !== $classroom && !\in_array($classroom->getId()->toRfc4122(), $classroomIds, true)) {
                    continue;
                }
                $visible[$event->getId()->toRfc4122()] = $this->present($event, $today, false);
            }
        }
        $rows = array_values($visible);
        usort($rows, static fn (array $a, array $b): int => [$a['starts_on'], $a['title']] <=> [$b['starts_on'], $b['title']]);

        return $rows;
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array{label: string, events: list<array<string, mixed>>}>
     */
    private function groupByMonth(array $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $key = substr((string) $row['starts_on'], 0, 7);
            $groups[$key][] = $row;
        }
        $out = [];
        foreach ($groups as $key => $events) {
            $month = (int) substr($key, 5, 2);
            $out[] = [
                'label' => (self::MONTHS[$month] ?? $key).' '.substr($key, 0, 4),
                'events' => $events,
            ];
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function present(InstitutionEvent $event, \DateTimeImmutable $today, bool $leadership): array
    {
        $classroom = $event->getClassroom();
        $end = $event->getEndsOn();

        return [
            'reference' => $this->hasher->workspaceReference('institution_event', $event->getId()),
            'title' => $event->getTitle(),
            'description' => $event->getDescription(),
            'kind' => $event->getKind()->label(),
            'starts_on' => $event->getStartsOn()->format('Y-m-d'),
            'ends_on' => $end?->format('Y-m-d'),
            'date_label' => null === $end || $end->format('Y-m-d') === $event->getStartsOn()->format('Y-m-d')
                ? $event->getStartsOn()->format('d.m.Y')
                : $event->getStartsOn()->format('d.m.Y').' – '.$end->format('d.m.Y'),
            'classroom' => $classroom?->getName() ?? 'Tüm kurum',
            'cancelled' => $event->isCancelled(),
            'past' => $event->lastDay() < $today,
            'can_cancel' => $leadership && !$event->isCancelled(),
        ];
    }

    /**
     * @return list<InstitutionEvent>
     */
    private function eventsForInstitution(Institution $institution): array
    {
        /** @var list<InstitutionEvent> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('e', 'c')
            ->from(InstitutionEvent::class, 'e')
            ->leftJoin('e.classroom', 'c')
            ->andWhere('e.institution = :i')->setParameter('i', $institution->getId(), 'uuid')
            ->orderBy('e.startsOn', 'ASC')
            ->addOrderBy('e.title', 'ASC')
            ->getQuery()
            ->getResult();

        return $rows;
    }

    private function eventForInstitution(Institution $institution, string $reference): InstitutionEvent
    {
        $reference = strtolower(trim($reference));
        foreach ($this->eventsForInstitution($institution) as $event) {
            if (hash_equals($this->hasher->workspaceReference('institution_event', $event->getId()), $reference)) {
                return $event;
            }
        }

        throw InstitutionCalendarException::because('Etkinlik bulunamadı.');
    }

    private function classroomFromReference(Institution $institution, string $reference): ?Classroom
    {
        $reference = strtolower(trim($reference));
        if ('' === $reference) {
            return null;
        }
        foreach ($this->activeClassrooms($institution) as $classroom) {
            if (hash_equals($this->hasher->workspaceReference('classroom', $classroom->getId()), $reference)) {
                return $classroom;
            }
        }

        throw InstitutionCalendarException::because('Sınıf bulunamadı.');
    }

    private function parseDate(string $value, string $message): \DateTimeImmutable
    {
        $value = trim($value);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$date instanceof \DateTimeImmutable || $date->format('Y-m-d') !== $value) {
            throw InstitutionCalendarException::because($message);
        }

        return $date;
    }

    /**
     * @return list<Classroom>
     */
    private function activeClassrooms(Institution $institution): array
    {
        /** @var list<Classroom> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Classroom::class, 'c')
            ->andWhere('c.institution = :i')->setParameter('i', $institution->getId(), 'uuid')
            ->andWhere('c.status = :s')->setParameter('s', ClassroomStatus::Active)
            ->orderBy('c.name', 'ASC')
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * @return list<InstitutionMembership>
     */
    private function memberships(User $user, InstitutionMembershipRole $role): array
    {
        /** @var list<InstitutionMembership> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('m', 'i')
            ->from(InstitutionMembership::class, 'm')
            ->innerJoin('m.institution', 'i')
            ->andWhere('m.user = :u')->setParameter('u', $user->getId(), 'uuid')
            ->andWhere('m.role = :r')->setParameter('r', $role)
            ->andWhere('m.status = :active')->setParameter('active', InstitutionMembershipStatus::Active)
            ->andWhere('i.status = :ia')->setParameter('ia', InstitutionStatus::Active)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * @return list<string>
     */
    private function studentClassroomIds(InstitutionMembership $membership): array
    {
        /** @var list<ClassroomStudentEnrollment> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('e', 'c')
            ->from(ClassroomStudentEnrollment::class, 'e')
            ->innerJoin('e.classroom', 'c')
            ->andWhere('e.studentMembership = :m')->setParameter('m', $membership->getId(), 'uuid')
            ->andWhere('e.status = :s')->setParameter('s', StudentEnrollmentStatus::Active)
            ->getQuery()
            ->getResult();

        return array_map(static fn (ClassroomStudentEnrollment $e): string => $e->getClassroom()->getId()->toRfc4122(), $rows);
    }

    /**
     * @return list<string>
     */
    private function teacherClassroomIds(InstitutionMembership $membership): array
    {
        /** @var list<ClassroomTeacherAssignment> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('t', 'c')
            ->from(ClassroomTeacherAssignment::class, 't')
            ->innerJoin('t.classroom', 'c')
            ->andWhere('t.teacherMembership = :m')->setParameter('m', $membership->getId(), 'uuid')
            ->andWhere('t.status = :s')->setParameter('s', TeacherAssignmentStatus::Active)
            ->getQuery()
            ->getResult();

        return array_map(static fn (ClassroomTeacherAssignment $t): string => $t->getClassroom()->getId()->toRfc4122(), $rows);
    }

    private function audit(User $actor, SecurityAuditAction $action, Institution $institution, ?Classroom $classroom, string $reason): void
    {
        $this->audit->record(new SecurityAuditContext(
            action: $action,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $actor,
            metadata: [
                'source' => 'institution_calendar_manager',
                'reason_code' => $reason,
                'institution_id' => $institution->getId()->toRfc4122(),
                'classroom_id' => $classroom?->getId()->toRfc4122(),
            ],
            captureRequestHashes: false,
        ), false);
    }
}
