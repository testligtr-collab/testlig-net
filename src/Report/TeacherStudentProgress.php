<?php

declare(strict_types=1);

namespace App\Report;

use App\Entity\Classroom;
use App\Entity\ClassroomStudentEnrollment;
use App\Entity\User;
use App\Enum\ScoringRunStatus;
use App\Enum\StudentEnrollmentStatus;
use App\Presentation\ResultPresentation;
use App\Service\InvitationCodeDigestHasher;
use Doctrine\ORM\EntityManagerInterface;

/**
 * M13: last classroom-test scores for one student the teacher currently teaches.
 */
final class TeacherStudentProgress
{
    public const LIMIT = 8;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly InvitationCodeDigestHasher $hasher,
        private readonly ResultPresentation $presentation,
    ) {
    }

    /** Average (%) below which a student with enough results is flagged for follow-up. */
    public const WATCH_BELOW = 50;
    public const WATCH_MIN_RESULTS = 2;

    /**
     * @return list<array{reference: string, name: string, average: int|null, results: int, watch: bool}>
     */
    public function students(Classroom $classroom): array
    {
        $averages = $this->averages($classroom);
        $out = [];
        foreach ($this->enrollments($classroom) as $enrollment) {
            $user = $enrollment->getStudentMembership()->getUser();
            $stat = $averages[$user->getId()->toRfc4122()] ?? null;
            $out[] = [
                'reference' => $this->hasher->workspaceReference('student_enrollment', $enrollment->getId()),
                'name' => trim($user->getFirstName().' '.$user->getLastName()),
                'average' => $stat['average'] ?? null,
                'results' => $stat['results'] ?? 0,
                'watch' => null !== $stat && $stat['results'] >= self::WATCH_MIN_RESULTS && $stat['average'] < self::WATCH_BELOW,
            ];
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return $out;
    }

    public function student(Classroom $classroom, string $reference): ?User
    {
        foreach ($this->enrollments($classroom) as $enrollment) {
            if (hash_equals($this->hasher->workspaceReference('student_enrollment', $enrollment->getId()), strtolower($reference))) {
                return $enrollment->getStudentMembership()->getUser();
            }
        }

        return null;
    }

    /**
     * @return list<array{title: string, percent: string, value: int, at: string}>
     */
    public function points(Classroom $classroom, User $student): array
    {
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT ar.title, sr.percentage, sr.completed_at
             FROM assessment_scoring_runs sr
             INNER JOIN (
                 SELECT attempt_id, MAX(run_number) AS max_run
                 FROM assessment_scoring_runs
                 WHERE status = :completed
                 GROUP BY attempt_id
             ) latest ON latest.attempt_id = sr.attempt_id AND latest.max_run = sr.run_number
             INNER JOIN assessment_attempts a ON a.id = sr.attempt_id
             INNER JOIN assessment_deliveries d ON d.id = sr.delivery_id
             INNER JOIN assessment_publications p ON p.id = d.assessment_publication_id
             INNER JOIN assessment_revisions ar ON ar.id = p.assessment_revision_id
             WHERE d.classroom_id = :classroom
               AND a.user_id = :student
               AND sr.status = :completed
             ORDER BY sr.completed_at DESC, sr.id DESC
             LIMIT '.self::LIMIT,
            [
                'classroom' => $classroom->getId()->toBinary(),
                'student' => $student->getId()->toBinary(),
                'completed' => ScoringRunStatus::Completed->value,
            ],
        );
        $rows = array_reverse($rows);
        $points = [];
        foreach ($rows as $row) {
            $raw = (string) $row['percentage'];
            $points[] = [
                'title' => (string) $row['title'],
                'percent' => $this->presentation->percent($raw) ?? '—',
                'value' => max(0, min(100, (int) round((float) $raw))),
                'at' => (string) $row['completed_at'],
            ];
        }

        return $points;
    }

    /**
     * Latest completed score per attempt, averaged per student, only for deliveries of this classroom.
     *
     * @return array<string, array{average: int, results: int}> user rfc4122 => stats
     */
    private function averages(Classroom $classroom): array
    {
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT a.user_id, AVG(sr.percentage) AS avg_pct, COUNT(*) AS results
             FROM assessment_scoring_runs sr
             INNER JOIN (
                 SELECT attempt_id, MAX(run_number) AS max_run
                 FROM assessment_scoring_runs
                 WHERE status = :completed
                 GROUP BY attempt_id
             ) latest ON latest.attempt_id = sr.attempt_id AND latest.max_run = sr.run_number
             INNER JOIN assessment_attempts a ON a.id = sr.attempt_id
             INNER JOIN assessment_deliveries d ON d.id = sr.delivery_id
             WHERE d.classroom_id = :classroom
               AND sr.status = :completed
             GROUP BY a.user_id',
            [
                'classroom' => $classroom->getId()->toBinary(),
                'completed' => ScoringRunStatus::Completed->value,
            ],
        );
        $out = [];
        foreach ($rows as $row) {
            $userId = $row['user_id'];
            if (!\is_string($userId) || 16 !== \strlen($userId)) {
                continue;
            }
            $out[\Symfony\Component\Uid\Uuid::fromBinary($userId)->toRfc4122()] = [
                'average' => max(0, min(100, (int) round((float) $row['avg_pct']))),
                'results' => (int) $row['results'],
            ];
        }

        return $out;
    }

    /**
     * @return list<ClassroomStudentEnrollment>
     */
    private function enrollments(Classroom $classroom): array
    {
        /** @var list<ClassroomStudentEnrollment> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('e', 'm', 'u')
            ->from(ClassroomStudentEnrollment::class, 'e')
            ->innerJoin('e.studentMembership', 'm')
            ->innerJoin('m.user', 'u')
            ->andWhere('e.classroom = :classroom')
            ->andWhere('e.status = :status')
            ->setParameter('classroom', $classroom->getId(), 'uuid')
            ->setParameter('status', StudentEnrollmentStatus::Active)
            ->getQuery()
            ->getResult();

        return $rows;
    }
}
