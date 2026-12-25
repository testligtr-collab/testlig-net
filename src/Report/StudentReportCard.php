<?php

declare(strict_types=1);

namespace App\Report;

use App\Attendance\AttendanceManager;
use App\Entity\Classroom;
use App\Entity\ClassroomStudentEnrollment;
use App\Entity\User;
use App\Enum\AttendanceStatus;
use App\Enum\StudentEnrollmentStatus;
use App\Gamification\StudentAchievements;
use App\Repository\StudentNoteRepository;
use App\Service\StudentTestHistoryQuery;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Öğrenci karnesi (Hüseyin, 25.12.2026): one page that gathers the student's own subject
 * success, strongest/weakest outcomes, finished tests, attendance, teacher notes and badges.
 *
 * Terms follow the Turkish school year by Istanbul date: 1. dönem September–January,
 * 2. dönem February–August. Tests, attendance and notes are limited to the chosen term;
 * subject and outcome success come from the mastery snapshots, which hold every answer.
 */
final class StudentReportCard
{
    private const ZONE = 'Europe/Istanbul';
    private const TOP = 3;

    public function __construct(
        private readonly StudentMasteryQuery $mastery,
        private readonly StudentTestHistoryQuery $history,
        private readonly AttendanceManager $attendance,
        private readonly StudentNoteRepository $notes,
        private readonly StudentAchievements $achievements,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @return list<array{key: string, label: string}>
     */
    public function periodChoices(): array
    {
        $current = $this->term(0);
        $previous = $this->term(-1);

        return [
            ['key' => 'bu-donem', 'label' => $current['label']],
            ['key' => 'gecen-donem', 'label' => $previous['label']],
            ['key' => 'tumu', 'label' => 'Tüm zamanlar'],
        ];
    }

    /**
     * @return array{key: string, label: string, from: ?\DateTimeImmutable, to: ?\DateTimeImmutable}
     */
    public function period(string $key): array
    {
        return match ($key) {
            'gecen-donem' => ['key' => 'gecen-donem'] + $this->term(-1),
            'tumu' => ['key' => 'tumu', 'label' => 'Tüm zamanlar', 'from' => null, 'to' => null],
            default => ['key' => 'bu-donem'] + $this->term(0),
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function build(User $student, string $periodKey): array
    {
        $period = $this->period($periodKey);
        $mastery = $this->mastery->forStudent($student->getId());

        $outcomes = [];
        foreach ($mastery['subjects'] as $subject) {
            foreach ($subject['rows'] as $row) {
                if (null === $row['code'] || $row['total'] < StudentMasteryQuery::MIN_QUESTIONS) {
                    continue;
                }
                $outcomes[] = ['subject' => $subject['name'], 'code' => $row['code'], 'description' => $row['description'], 'percent' => $row['percent'], 'total' => $row['total']];
            }
        }
        $strong = array_values(array_filter($outcomes, static fn (array $o): bool => $o['percent'] >= 80));
        usort($strong, static fn (array $a, array $b): int => [$b['percent'], $b['total']] <=> [$a['percent'], $a['total']]);
        $weak = array_values(array_filter($outcomes, static fn (array $o): bool => $o['percent'] < StudentMasteryQuery::WEAK_BELOW));
        usort($weak, static fn (array $a, array $b): int => [$a['percent'], -$a['total']] <=> [$b['percent'], -$b['total']]);

        $scores = $this->history->scoresBetween($student, $period['from'], $period['to']);
        $bySubject = [];
        foreach ($scores as $score) {
            $bySubject[$score['subject']][] = $score['percent'];
        }
        ksort($bySubject);
        $testSubjects = [];
        foreach ($bySubject as $name => $values) {
            $testSubjects[] = ['name' => (string) $name, 'count' => \count($values), 'average' => (int) round(array_sum($values) / \count($values))];
        }

        $absent = $late = $excused = 0;
        foreach ($this->attendance->forStudent($student)['records'] as $record) {
            if (!$this->inPeriod($record->getAttendedOn(), $period, true)) {
                continue;
            }
            match ($record->getStatus()) {
                AttendanceStatus::Absent => ++$absent,
                AttendanceStatus::Late => ++$late,
                AttendanceStatus::Excused => ++$excused,
                default => null,
            };
        }

        $notes = [];
        foreach ($this->notes->forStudent($student) as $note) {
            if (!$this->inPeriod($note->getCreatedAt(), $period, false)) {
                continue;
            }
            $author = $note->getAuthor();
            $notes[] = [
                'author' => trim($author->getFirstName().' '.$author->getLastName()),
                'classroom' => $note->getClassroom()->getName(),
                'body' => $note->getBody(),
                'created_at' => $note->getCreatedAt(),
            ];
        }

        $achievements = $this->achievements->forStudent($student);
        $earned = array_values(array_map(static fn (array $b): string => $b['title'], array_filter($achievements['badges'], static fn (array $b): bool => $b['earned'])));

        return [
            'student_name' => trim($student->getFirstName().' '.$student->getLastName()),
            'period' => $period,
            'subjects' => array_map(static fn (array $s): array => ['name' => $s['name'], 'percent' => $s['percent'], 'correct' => $s['correct'], 'total' => $s['total']], $mastery['subjects']),
            'strong' => \array_slice($strong, 0, self::TOP),
            'weak' => \array_slice($weak, 0, self::TOP),
            'tests' => [
                'count' => \count($scores),
                'average' => [] === $scores ? null : (int) round(array_sum(array_column($scores, 'percent')) / \count($scores)),
                'subjects' => $testSubjects,
            ],
            'attendance' => ['absent' => $absent, 'late' => $late, 'excused' => $excused],
            'notes' => $notes,
            'level' => $achievements['level'],
            'points' => $achievements['points'],
            'badges' => $earned,
            'generated_at' => \DateTimeImmutable::createFromInterface($this->clock->now()),
        ];
    }

    /**
     * Active students of a classroom, by name, for the class-wide print.
     *
     * @return list<User>
     */
    public function classroomStudents(Classroom $classroom): array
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
        $users = array_map(static fn (ClassroomStudentEnrollment $e): User => $e->getStudentMembership()->getUser(), $rows);
        usort($users, static fn (User $a, User $b): int => strcmp($a->getFirstName().' '.$a->getLastName(), $b->getFirstName().' '.$b->getLastName()));

        return $users;
    }

    /**
     * @return array{label: string, from: \DateTimeImmutable, to: \DateTimeImmutable}
     */
    private function term(int $offset): array
    {
        $zone = new \DateTimeZone(self::ZONE);
        $today = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($zone);
        $year = (int) $today->format('Y');
        $month = (int) $today->format('n');
        // Index terms: 2*schoolYearStart + (0 for 1. dönem, 1 for 2. dönem).
        $index = $month >= 9 ? 2 * $year : ($month >= 2 ? 2 * ($year - 1) + 1 : 2 * ($year - 1));
        $index += $offset;
        $start = intdiv($index, 2);
        $second = 1 === $index % 2;
        $from = $second ? new \DateTimeImmutable(\sprintf('%d-02-01 00:00:00', $start + 1), $zone) : new \DateTimeImmutable(\sprintf('%d-09-01 00:00:00', $start), $zone);
        $to = $second ? new \DateTimeImmutable(\sprintf('%d-09-01 00:00:00', $start + 1), $zone) : new \DateTimeImmutable(\sprintf('%d-02-01 00:00:00', $start + 1), $zone);

        return [
            'label' => \sprintf('%d–%d %s', $start, $start + 1, $second ? '2. dönem' : '1. dönem'),
            'from' => $from->setTimezone(new \DateTimeZone('UTC')),
            'to' => $to->setTimezone(new \DateTimeZone('UTC')),
        ];
    }

    /**
     * @param array{from: ?\DateTimeImmutable, to: ?\DateTimeImmutable} $period
     */
    private function inPeriod(\DateTimeImmutable $moment, array $period, bool $isLocalDate): bool
    {
        if (null === $period['from'] || null === $period['to']) {
            return true;
        }
        $zone = new \DateTimeZone(self::ZONE);
        // Attendance days are calendar dates: compare as Istanbul dates.
        $value = $isLocalDate ? new \DateTimeImmutable($moment->format('Y-m-d').' 12:00:00', $zone) : $moment;

        return $value >= $period['from'] && $value < $period['to'];
    }
}
