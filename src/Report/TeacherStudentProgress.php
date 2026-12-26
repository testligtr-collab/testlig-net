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

    /**
     * @return list<array{reference: string, name: string}>
     */
    public function students(Classroom $classroom): array
    {
        $out = [];
        foreach ($this->enrollments($classroom) as $enrollment) {
            $user = $enrollment->getStudentMembership()->getUser();
            $out[] = [
                'reference' => $this->hasher->workspaceReference('student_enrollment', $enrollment->getId()),
                'name' => trim($user->getFirstName().' '.$user->getLastName()),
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
