<?php

declare(strict_types=1);

namespace App\Service\Admin;

use App\Entity\AccessLicense;
use App\Entity\AssessmentAttempt;
use App\Entity\AssessmentScoringRun;
use App\Entity\Classroom;
use App\Entity\ClassroomStudentEnrollment;
use App\Entity\HomeworkAssignment;
use App\Entity\HomeworkRecipient;
use App\Entity\HomeworkSubmission;
use App\Entity\InstitutionBranch;
use App\Entity\InstitutionMembership;
use App\Entity\ParentStudentLink;
use App\Entity\StudentProfile;
use App\Entity\User;
use App\Enum\AccessLicenseStatus;
use App\Enum\AssessmentAttemptStatus;
use App\Enum\HomeworkSubmissionStatus;
use App\Enum\InstitutionBranchStatus;
use App\Enum\InstitutionMembershipRole;
use App\Enum\InstitutionMembershipStatus;
use App\Enum\ParentStudentLinkStatus;
use App\Enum\ScoringRunStatus;
use App\Enum\StudentEnrollmentStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Read-only profile, activity and count data for the people and institution admin screens.
 */
final class AdminPeopleOverviewQuery
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /**
     * @return array{
     *     classroom: ?string,
     *     school: ?string,
     *     lastLoginAt: ?\DateTimeImmutable,
     *     parent: ?string,
     *     license: ?string,
     *     connections: list<array{id: string, name: string, role: string, initials: string, href: ?string}>,
     *     completedTests: ?int,
     *     averageSuccess: ?int,
     *     pendingHomework: ?int,
     *     subjects: list<array{name: string, percent: int}>,
     *     activities: list<array{title: string, detail: string, at: \DateTimeImmutable}>
     * }
     */
    public function userProfile(Uuid $userId): array
    {
        $user = $this->em->find(User::class, $userId);

        $classrooms = $this->em->createQueryBuilder()
            ->select('c.name AS name')
            ->from(ClassroomStudentEnrollment::class, 'e')
            ->join('e.studentMembership', 'm')
            ->join('e.classroom', 'c')
            ->andWhere('m.user = :user')
            ->andWhere('e.status = :active')
            ->setParameter('user', $userId, 'uuid')
            ->setParameter('active', StudentEnrollmentStatus::Active)
            ->getQuery()
            ->getArrayResult();

        $schools = $this->em->createQueryBuilder()
            ->select('i.name AS name', 'm.role AS role')
            ->from(InstitutionMembership::class, 'm')
            ->join('m.institution', 'i')
            ->andWhere('m.user = :user')
            ->andWhere('m.status = :active')
            ->setParameter('user', $userId, 'uuid')
            ->setParameter('active', InstitutionMembershipStatus::Active)
            ->getQuery()
            ->getArrayResult();

        $profile = $this->em->getRepository(StudentProfile::class)->findOneBy(['user' => $userId]);
        $schoolNames = array_values(array_unique(array_map(static fn (array $row): string => (string) $row['name'], $schools)));
        if ([] === $schoolNames && $profile instanceof StudentProfile && null !== $profile->getSchoolName() && '' !== $profile->getSchoolName()) {
            $schoolNames[] = $profile->getSchoolName();
        }

        $parents = $this->em->createQueryBuilder()
            ->select('l', 'p')
            ->from(ParentStudentLink::class, 'l')
            ->join('l.parent', 'p')
            ->andWhere('l.student = :user')
            ->andWhere('l.status = :verified')
            ->setParameter('user', $userId, 'uuid')
            ->setParameter('verified', ParentStudentLinkStatus::Verified)
            ->getQuery()
            ->getResult();
        $children = $this->em->createQueryBuilder()
            ->select('l', 's')
            ->from(ParentStudentLink::class, 'l')
            ->join('l.student', 's')
            ->andWhere('l.parent = :user')
            ->andWhere('l.status = :verified')
            ->setParameter('user', $userId, 'uuid')
            ->setParameter('verified', ParentStudentLinkStatus::Verified)
            ->getQuery()
            ->getResult();

        $connections = [];
        $parentNames = [];
        foreach ($parents as $link) {
            if ($link instanceof ParentStudentLink) {
                $parent = $link->getParent();
                $parentNames[] = $this->name($parent);
                $connections[] = $this->connection($parent, 'Veli');
            }
        }
        foreach ($children as $link) {
            if ($link instanceof ParentStudentLink) {
                $connections[] = $this->connection($link->getStudent(), 'Öğrenci');
            }
        }

        $teachers = $this->em->createQueryBuilder()
            ->select('DISTINCT a', 'tm', 'tu')
            ->from(\App\Entity\ClassroomTeacherAssignment::class, 'a')
            ->join('a.teacherMembership', 'tm')
            ->join('tm.user', 'tu')
            ->join(ClassroomStudentEnrollment::class, 'e', 'WITH', 'e.classroom = a.classroom')
            ->join('e.studentMembership', 'sm')
            ->andWhere('sm.user = :user')
            ->andWhere('e.status = :activeEnrollment')
            ->andWhere('a.status = :activeAssignment')
            ->setParameter('user', $userId, 'uuid')
            ->setParameter('activeEnrollment', StudentEnrollmentStatus::Active)
            ->setParameter('activeAssignment', \App\Enum\TeacherAssignmentStatus::Active)
            ->setMaxResults(10)
            ->getQuery()
            ->getResult();
        $seenTeachers = [];
        foreach ($teachers as $assignment) {
            if ($assignment instanceof \App\Entity\ClassroomTeacherAssignment) {
                $teacher = $assignment->getTeacherMembership()->getUser();
                $teacherId = $teacher->getId()->toRfc4122();
                if (!isset($seenTeachers[$teacherId])) {
                    $seenTeachers[$teacherId] = true;
                    $connections[] = $this->connection($teacher, 'Öğretmen');
                }
            }
        }

        foreach ($schools as $school) {
            $role = $school['role'] instanceof InstitutionMembershipRole ? $school['role']->value : (string) $school['role'];
            $connections[] = [
                'id' => '',
                'name' => (string) $school['name'],
                'role' => 'Kurum'.('' !== $role ? ' · '.match ($role) {
                    'owner' => 'Kurum sahibi',
                    'manager' => 'Yönetici',
                    'teacher' => 'Öğretmen',
                    'staff' => 'Personel',
                    'student' => 'Öğrenci',
                    default => $role,
                } : ''),
                'initials' => mb_strtoupper(mb_substr((string) $school['name'], 0, 2)),
                'href' => null,
            ];
        }

        $licenses = $this->em->createQueryBuilder()
            ->select('pkg.name AS name', 'l.validUntil AS validUntil')
            ->from(AccessLicense::class, 'l')
            ->join('l.package', 'pkg')
            ->andWhere('l.user = :user')
            ->andWhere('l.status = :active')
            ->setParameter('user', $userId, 'uuid')
            ->setParameter('active', AccessLicenseStatus::Active)
            ->orderBy('l.validUntil', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getArrayResult();
        $license = null;
        if ([] !== $licenses) {
            $until = $licenses[0]['validUntil'];
            $license = (string) $licenses[0]['name'].($until instanceof \DateTimeImmutable ? ' · '.$until->format('d.m.Y') : '');
        }

        $completed = (int) $this->em->createQueryBuilder()
            ->select('COUNT(a.id)')
            ->from(AssessmentAttempt::class, 'a')
            ->andWhere('a.user = :user')
            ->andWhere('a.status = :submitted')
            ->setParameter('user', $userId, 'uuid')
            ->setParameter('submitted', AssessmentAttemptStatus::Submitted)
            ->getQuery()
            ->getSingleScalarResult();

        $subjectRows = $this->em->createQueryBuilder()
            ->select('s.name AS subject', 'AVG(r.percentage) AS percent', 'COUNT(r.id) AS runs')
            ->from(AssessmentScoringRun::class, 'r')
            ->join('r.assessment', 'assessment')
            ->leftJoin('assessment.subject', 's')
            ->andWhere('r.user = :user')
            ->andWhere('r.status = :completed')
            ->setParameter('user', $userId, 'uuid')
            ->setParameter('completed', ScoringRunStatus::Completed)
            ->groupBy('s.id')
            ->addGroupBy('s.name')
            ->getQuery()
            ->getArrayResult();
        $subjects = [];
        $weighted = 0.0;
        $runs = 0;
        foreach ($subjectRows as $row) {
            $count = (int) $row['runs'];
            $percent = (float) $row['percent'];
            $weighted += $percent * $count;
            $runs += $count;
            if (null !== $row['subject']) {
                $subjects[] = ['name' => (string) $row['subject'], 'percent' => (int) round($percent)];
            }
        }

        $recipientCount = (int) $this->em->createQueryBuilder()
            ->select('COUNT(r.id)')
            ->from(HomeworkRecipient::class, 'r')
            ->andWhere('r.studentUser = :user')
            ->setParameter('user', $userId, 'uuid')
            ->getQuery()
            ->getSingleScalarResult();
        $submittedHomework = (int) $this->em->createQueryBuilder()
            ->select('COUNT(DISTINCT r.id)')
            ->from(HomeworkSubmission::class, 's')
            ->join('s.recipient', 'r')
            ->andWhere('r.studentUser = :user')
            ->andWhere('s.status = :submitted')
            ->setParameter('user', $userId, 'uuid')
            ->setParameter('submitted', HomeworkSubmissionStatus::Submitted)
            ->getQuery()
            ->getSingleScalarResult();

        $activities = [];
        $attempts = $this->em->createQueryBuilder()
            ->select('a.submittedAt AS at', 'revision.title AS title')
            ->from(AssessmentAttempt::class, 'a')
            ->join('a.assessmentRevision', 'revision')
            ->andWhere('a.user = :user')
            ->andWhere('a.submittedAt IS NOT NULL')
            ->setParameter('user', $userId, 'uuid')
            ->orderBy('a.submittedAt', 'DESC')
            ->setMaxResults(5)
            ->getQuery()
            ->getArrayResult();
        foreach ($attempts as $attempt) {
            if ($attempt['at'] instanceof \DateTimeImmutable) {
                $activities[] = ['title' => 'Testi bitirdi', 'detail' => (string) ($attempt['title'] ?? ''), 'at' => $attempt['at']];
            }
        }
        $submissions = $this->em->createQueryBuilder()
            ->select('s.submittedAt AS at', 'assignment.title AS title')
            ->from(HomeworkSubmission::class, 's')
            ->join('s.assignment', 'assignment')
            ->andWhere('s.studentUser = :user')
            ->andWhere('s.submittedAt IS NOT NULL')
            ->setParameter('user', $userId, 'uuid')
            ->orderBy('s.submittedAt', 'DESC')
            ->setMaxResults(5)
            ->getQuery()
            ->getArrayResult();
        foreach ($submissions as $submission) {
            if ($submission['at'] instanceof \DateTimeImmutable) {
                $activities[] = ['title' => 'Ödev teslim etti', 'detail' => (string) $submission['title'], 'at' => $submission['at']];
            }
        }
        $lastLoginAt = $user instanceof User ? $user->getLastLoginAt() : null;
        if (null !== $lastLoginAt) {
            $activities[] = ['title' => 'Giriş yaptı', 'detail' => '', 'at' => $lastLoginAt];
        }
        usort($activities, static fn (array $a, array $b): int => $b['at'] <=> $a['at']);

        return [
            'classroom' => [] === $classrooms ? null : implode(', ', array_unique(array_map(static fn (array $row): string => (string) $row['name'], $classrooms))),
            'school' => [] === $schoolNames ? null : implode(', ', $schoolNames),
            'lastLoginAt' => $lastLoginAt,
            'parent' => [] === $parentNames ? null : implode(', ', $parentNames),
            'license' => $license,
            'connections' => $connections,
            'completedTests' => $completed > 0 ? $completed : null,
            'averageSuccess' => $runs > 0 ? (int) round($weighted / $runs) : null,
            'pendingHomework' => $recipientCount > 0 ? max(0, $recipientCount - $submittedHomework) : null,
            'subjects' => $subjects,
            'activities' => \array_slice($activities, 0, 6),
        ];
    }

    /**
     * @param list<Uuid> $institutionIds
     *
     * @return array<string, array{branches: int, classrooms: int, students: int}>
     */
    public function institutionCounts(array $institutionIds): array
    {
        $result = [];
        foreach ($institutionIds as $id) {
            $result[$id->toRfc4122()] = ['branches' => 0, 'classrooms' => 0, 'students' => 0];
        }
        if ([] === $institutionIds) {
            return $result;
        }

        $queries = [
            'branches' => $this->em->createQueryBuilder()
                ->select('IDENTITY(b.institution) AS institutionId', 'COUNT(b.id) AS cnt')
                ->from(InstitutionBranch::class, 'b')
                ->andWhere('b.institution IN (:ids)')
                ->andWhere('b.status != :archived')
                ->setParameter('archived', InstitutionBranchStatus::Archived),
            'classrooms' => $this->em->createQueryBuilder()
                ->select('IDENTITY(c.institution) AS institutionId', 'COUNT(c.id) AS cnt')
                ->from(Classroom::class, 'c')
                ->andWhere('c.institution IN (:ids)')
                ->andWhere('c.status = :active')
                ->setParameter('active', \App\Enum\ClassroomStatus::Active),
            'students' => $this->em->createQueryBuilder()
                ->select('IDENTITY(m.institution) AS institutionId', 'COUNT(m.id) AS cnt')
                ->from(InstitutionMembership::class, 'm')
                ->andWhere('m.institution IN (:ids)')
                ->andWhere('m.status = :active')
                ->andWhere('m.role = :student')
                ->setParameter('active', InstitutionMembershipStatus::Active)
                ->setParameter('student', InstitutionMembershipRole::Student),
        ];
        foreach ($queries as $key => $qb) {
            $rows = $qb->setParameter('ids', $this->binaryIds($institutionIds), \Doctrine\DBAL\ArrayParameterType::STRING)->groupBy('institutionId')->getQuery()->getArrayResult();
            foreach ($rows as $row) {
                $id = $this->key($row['institutionId']);
                if (isset($result[$id])) {
                    $result[$id][$key] = (int) $row['cnt'];
                }
            }
        }

        return $result;
    }

    /**
     * @return array{
     *     students: list<array{id: string, name: string, initials: string, activity: ?int, success: ?int, homework: ?string}>,
     *     averageSuccess: ?int,
     *     homeworkRate: ?int,
     *     activeThisWeek: ?int,
     *     homework: list<array{title: string, dueAt: \DateTimeImmutable, recipients: int, submitted: int}>,
     *     tests: list<array{title: string, attempts: int}>,
     *     attention: list<string>
     * }
     */
    public function classroomOverview(Uuid $classroomId): array
    {
        $enrollments = $this->em->createQueryBuilder()
            ->select('e', 'm', 'u')
            ->from(ClassroomStudentEnrollment::class, 'e')
            ->join('e.studentMembership', 'm')
            ->join('m.user', 'u')
            ->andWhere('e.classroom = :classroom')
            ->andWhere('e.status = :active')
            ->setParameter('classroom', $classroomId, 'uuid')
            ->setParameter('active', StudentEnrollmentStatus::Active)
            ->orderBy('u.lastName', 'ASC')
            ->addOrderBy('u.firstName', 'ASC')
            ->getQuery()
            ->getResult();

        $studentsByEnrollment = [];
        foreach ($enrollments as $enrollment) {
            if ($enrollment instanceof ClassroomStudentEnrollment) {
                $student = $enrollment->getStudentMembership()->getUser();
                $studentsByEnrollment[$student->getId()->toRfc4122()] = $student;
            }
        }
        $enrollments = array_values($studentsByEnrollment);
        $userIds = array_map(static fn (User $student): Uuid => $student->getId(), $enrollments);

        $success = [];
        $activity = [];
        $homework = [];
        $weekStart = new \DateTimeImmutable('-7 days');
        $activeWeek = [];
        if ([] !== $userIds) {
            foreach ($this->em->createQueryBuilder()
                ->select('IDENTITY(r.user) AS userId', 'AVG(r.percentage) AS percent')
                ->from(AssessmentScoringRun::class, 'r')
                ->andWhere('r.user IN (:ids)')
                ->andWhere('r.status = :completed')
                ->setParameter('ids', $this->binaryIds($userIds), \Doctrine\DBAL\ArrayParameterType::STRING)
                ->setParameter('completed', ScoringRunStatus::Completed)
                ->groupBy('r.user')
                ->getQuery()->getArrayResult() as $row) {
                $success[$this->key($row['userId'])] = (int) round((float) $row['percent']);
            }

            foreach ($this->em->createQueryBuilder()
                ->select('IDENTITY(a.user) AS userId', 'COUNT(a.id) AS cnt', 'MAX(a.lastActivityAt) AS lastAt')
                ->from(AssessmentAttempt::class, 'a')
                ->andWhere('a.user IN (:ids)')
                ->setParameter('ids', $this->binaryIds($userIds), \Doctrine\DBAL\ArrayParameterType::STRING)
                ->groupBy('a.user')
                ->getQuery()->getArrayResult() as $row) {
                $key = $this->key($row['userId']);
                $activity[$key] = (int) $row['cnt'];
                if ($row['lastAt'] instanceof \DateTimeImmutable && $row['lastAt'] >= $weekStart) {
                    $activeWeek[$key] = true;
                }
            }

            foreach ($this->em->createQueryBuilder()
                ->select('IDENTITY(r.studentUser) AS userId', 'COUNT(DISTINCT r.id) AS total')
                ->from(HomeworkRecipient::class, 'r')
                ->join('r.enrollment', 'e')
                ->andWhere('e.classroom = :classroom')
                ->andWhere('r.studentUser IN (:ids)')
                ->setParameter('classroom', $classroomId, 'uuid')
                ->setParameter('ids', $this->binaryIds($userIds), \Doctrine\DBAL\ArrayParameterType::STRING)
                ->groupBy('r.studentUser')
                ->getQuery()->getArrayResult() as $row) {
                $homework[$this->key($row['userId'])] = ['total' => (int) $row['total'], 'submitted' => 0];
            }
            foreach ($this->em->createQueryBuilder()
                ->select('IDENTITY(r.studentUser) AS userId', 'COUNT(DISTINCT r.id) AS submitted')
                ->from(HomeworkSubmission::class, 's')
                ->join('s.recipient', 'r')
                ->join('r.enrollment', 'e')
                ->andWhere('e.classroom = :classroom')
                ->andWhere('s.status = :submitted')
                ->andWhere('r.studentUser IN (:ids)')
                ->setParameter('classroom', $classroomId, 'uuid')
                ->setParameter('submitted', HomeworkSubmissionStatus::Submitted)
                ->setParameter('ids', $this->binaryIds($userIds), \Doctrine\DBAL\ArrayParameterType::STRING)
                ->groupBy('r.studentUser')
                ->getQuery()->getArrayResult() as $row) {
                $key = $this->key($row['userId']);
                if (isset($homework[$key])) {
                    $homework[$key]['submitted'] = (int) $row['submitted'];
                }
            }
            foreach ($enrollments as $student) {
                if (null !== $student->getLastLoginAt() && $student->getLastLoginAt() >= $weekStart) {
                    $activeWeek[$student->getId()->toRfc4122()] = true;
                }
            }
        }

        $students = [];
        $maxActivity = max([1, ...array_values($activity)]);
        foreach ($enrollments as $student) {
            $key = $student->getId()->toRfc4122();
            $hw = null;
            if (isset($homework[$key])) {
                $missing = $homework[$key]['total'] - $homework[$key]['submitted'];
                $hw = $missing > 0 ? $missing.' eksik' : 'Tamam';
            }
            $students[] = [
                'id' => $key,
                'name' => $this->name($student),
                'initials' => $this->initials($student),
                'activity' => isset($activity[$key]) ? (int) round($activity[$key] / $maxActivity * 100) : null,
                'success' => $success[$key] ?? null,
                'homework' => $hw,
            ];
        }

        $recipientTotal = 0;
        $submittedTotal = 0;
        foreach ($homework as $item) {
            $recipientTotal += $item['total'];
            $submittedTotal += $item['submitted'];
        }

        $assignments = [];
        foreach ($this->em->createQueryBuilder()
            ->select('a')
            ->from(HomeworkAssignment::class, 'a')
            ->andWhere('a.classroom = :classroom')
            ->setParameter('classroom', $classroomId, 'uuid')
            ->orderBy('a.dueAt', 'DESC')
            ->setMaxResults(20)
            ->getQuery()->getResult() as $assignment) {
            if (!$assignment instanceof HomeworkAssignment) {
                continue;
            }
            $submitted = (int) $this->em->createQueryBuilder()
                ->select('COUNT(DISTINCT s.recipient)')
                ->from(HomeworkSubmission::class, 's')
                ->andWhere('s.assignment = :assignment')
                ->andWhere('s.status = :submitted')
                ->setParameter('assignment', $assignment->getId(), 'uuid')
                ->setParameter('submitted', HomeworkSubmissionStatus::Submitted)
                ->getQuery()->getSingleScalarResult();
            $assignments[] = [
                'title' => $assignment->getTitle(),
                'dueAt' => $assignment->getDueAt(),
                'recipients' => $assignment->getRecipientCount(),
                'submitted' => $submitted,
            ];
        }

        $tests = [];
        foreach ($this->em->createQueryBuilder()
            ->select('revision.title AS title', 'COUNT(DISTINCT a.id) AS attempts')
            ->from(AssessmentAttempt::class, 'a')
            ->join('a.assessmentRevision', 'revision')
            ->join('a.assessment', 'assessment')
            ->join('a.studentMembership', 'm')
            ->join(ClassroomStudentEnrollment::class, 'e', 'WITH', 'e.studentMembership = m')
            ->andWhere('e.classroom = :classroom')
            ->andWhere('e.status = :active')
            ->setParameter('classroom', $classroomId, 'uuid')
            ->setParameter('active', StudentEnrollmentStatus::Active)
            ->groupBy('assessment.id')
            ->addGroupBy('revision.title')
            ->setMaxResults(20)
            ->getQuery()->getArrayResult() as $row) {
            $tests[] = ['title' => (string) $row['title'], 'attempts' => (int) $row['attempts']];
        }

        $attention = [];
        $inactive = [];
        foreach ($students as $student) {
            if (!isset($activeWeek[$student['id']]) && null !== $student['activity']) {
                $inactive[] = $student['name'];
            }
        }
        if ([] !== $inactive) {
            $attention[] = \count($inactive).' öğrenci bu hafta etkinlik göstermedi: '.implode(', ', \array_slice($inactive, 0, 5)).'.';
        }
        $missingHomework = array_values(array_filter($students, static fn (array $student): bool => null !== $student['homework'] && 'Tamam' !== $student['homework']));
        if ([] !== $missingHomework) {
            $attention[] = \count($missingHomework).' öğrencinin eksik ödevi var.';
        }

        $successValues = array_values($success);

        return [
            'students' => $students,
            'averageSuccess' => [] === $successValues ? null : (int) round(array_sum($successValues) / \count($successValues)),
            'homeworkRate' => $recipientTotal > 0 ? (int) round($submittedTotal / $recipientTotal * 100) : null,
            'activeThisWeek' => [] === $students || ([] === $activity && [] === array_filter($enrollments, static fn (User $u): bool => null !== $u->getLastLoginAt())) ? null : \count($activeWeek),
            'homework' => $assignments,
            'tests' => $tests,
            'attention' => $attention,
        ];
    }

    private function key(mixed $id): string
    {
        if ($id instanceof Uuid) {
            return $id->toRfc4122();
        }
        $value = (string) $id;
        if (16 === \strlen($value)) {
            return Uuid::fromBinary($value)->toRfc4122();
        }
        if (32 === \strlen($value) && ctype_xdigit($value)) {
            return Uuid::fromString($value)->toRfc4122();
        }

        return $value;
    }

    /**
     * @param list<Uuid> $ids
     *
     * @return list<string>
     */
    private function binaryIds(array $ids): array
    {
        return array_map(static fn (Uuid $id): string => $id->toBinary(), $ids);
    }

    private function name(User $user): string
    {
        $name = trim($user->getFirstName().' '.$user->getLastName());

        return '' !== $name ? $name : $user->getEmail();
    }

    private function initials(User $user): string
    {
        $initials = mb_strtoupper(mb_substr(trim($user->getFirstName()), 0, 1).mb_substr(trim($user->getLastName()), 0, 1));

        return '' !== $initials ? $initials : '?';
    }

    /**
     * @return array{id: string, name: string, role: string, initials: string, href: ?string}
     */
    private function connection(User $user, string $role): array
    {
        return [
            'id' => $user->getId()->toRfc4122(),
            'name' => $this->name($user),
            'role' => $role,
            'initials' => $this->initials($user),
            'href' => null,
        ];
    }
}
