<?php

declare(strict_types=1);

namespace App\Service\Homework;

use App\Dto\HomeworkTeacherAssignmentStats;
use App\Dto\HomeworkTeacherPendingEvaluation;
use App\Dto\HomeworkTeacherPendingEvaluations;
use App\Dto\HomeworkTeacherSubmissionDetail;
use App\Dto\HomeworkTeacherSubmissionRow;
use App\Entity\ClassroomTeacherAssignment;
use App\Entity\HomeworkAssignment;
use App\Entity\HomeworkRecipient;
use App\Entity\HomeworkSubmission;
use App\Entity\User;
use App\Enum\AcademicYearStatus;
use App\Enum\ClassroomStatus;
use App\Enum\HomeworkSubmissionStatus;
use App\Enum\InstitutionMembershipRole;
use App\Enum\InstitutionMembershipStatus;
use App\Enum\InstitutionStatus;
use App\Enum\TeacherAssignmentStatus;
use App\Repository\HomeworkSubmissionAttachmentRepository;
use App\Time\UtcInstant;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\Uid\Uuid;

/**
 * Teacher read models for submitted homework. Never selects draft bodies.
 */
final class HomeworkTeacherSubmissionQuery
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly HomeworkTeacherEvaluationScope $scope,
        private readonly HomeworkTeacherScope $teacherScope,
        private readonly HomeworkSubmissionAttachmentRepository $attachments,
    ) {
    }

    public function statsFor(User $actor, HomeworkAssignment $assignment): ?HomeworkTeacherAssignmentStats
    {
        if (!$this->actorSeesAssignment($actor, $assignment)) {
            return null;
        }

        /** @var array{recipients: int|string, submitted: int|string, evaluated: int|string}|null $row */
        $row = $this->entityManager->createQueryBuilder()
            ->select(
                'COUNT(r.id) AS recipients',
                'COALESCE(SUM(CASE WHEN s.status = :submitted THEN 1 ELSE 0 END), 0) AS submitted',
                'COALESCE(SUM(CASE WHEN s.status = :submitted AND s.currentEvaluation IS NOT NULL THEN 1 ELSE 0 END), 0) AS evaluated',
            )
            ->from(HomeworkRecipient::class, 'r')
            ->leftJoin(
                HomeworkSubmission::class,
                's',
                'WITH',
                's.recipient = r AND s.status = :submitted',
            )
            ->andWhere('r.assignment = :assignment')
            ->setParameter('assignment', $assignment->getId(), 'uuid')
            ->setParameter('submitted', HomeworkSubmissionStatus::Submitted)
            ->getQuery()
            ->getOneOrNullResult();

        if (null === $row) {
            return new HomeworkTeacherAssignmentStats(0, 0, 0);
        }

        return new HomeworkTeacherAssignmentStats(
            (int) $row['recipients'],
            (int) $row['submitted'],
            (int) $row['evaluated'],
        );
    }

    /**
     * @return list<HomeworkTeacherSubmissionRow>|null
     */
    public function recipientRows(User $actor, HomeworkAssignment $assignment): ?array
    {
        if (!$this->actorSeesAssignment($actor, $assignment)) {
            return null;
        }

        /** @var list<array{
         *     recipientId: Uuid|string,
         *     firstName: string,
         *     lastName: string,
         *     submissionId: Uuid|string|null,
         *     submittedAt: mixed,
         *     evaluationId: Uuid|string|null,
         *     label: mixed
         * }> $rows
         */
        $rows = $this->entityManager->createQueryBuilder()
            ->select(
                'r.id AS recipientId',
                'u.firstName AS firstName',
                'u.lastName AS lastName',
                's.id AS submissionId',
                's.submittedAt AS submittedAt',
                'e.id AS evaluationId',
                'e.label AS label',
            )
            ->from(HomeworkRecipient::class, 'r')
            ->innerJoin('r.studentUser', 'u')
            ->leftJoin(
                HomeworkSubmission::class,
                's',
                'WITH',
                's.recipient = r AND s.status = :submitted',
            )
            ->leftJoin('s.currentEvaluation', 'e')
            ->andWhere('r.assignment = :assignment')
            ->setParameter('assignment', $assignment->getId(), 'uuid')
            ->setParameter('submitted', HomeworkSubmissionStatus::Submitted)
            ->orderBy('u.lastName', 'ASC')
            ->addOrderBy('u.firstName', 'ASC')
            ->addOrderBy('r.id', 'ASC')
            ->getQuery()
            ->getArrayResult();

        $out = [];
        foreach ($rows as $row) {
            $submissionId = self::optionalUuid($row['submissionId']);
            $hasSubmission = null !== $submissionId;
            $label = $row['label'] ?? null;
            $labelKey = null;
            $labelTr = null;
            if ($hasSubmission && null !== $label) {
                $rawLabel = $label instanceof \BackedEnum ? (string) $label->value : (string) $label;
                $labelKey = '' !== $rawLabel ? $rawLabel : null;
                $labelTr = match ($labelKey) {
                    'reviewed' => 'İncelendi',
                    'needs_rework' => 'Yeniden çalışılmalı',
                    default => null,
                };
            }
            $out[] = new HomeworkTeacherSubmissionRow(
                recipientId: self::uuidString($row['recipientId']),
                studentDisplayName: trim($row['firstName'].' '.$row['lastName']),
                stateKey: $hasSubmission ? (null === $labelKey ? 'submitted' : 'evaluated') : 'awaiting',
                stateLabel: $hasSubmission
                    ? (null === $labelTr ? 'Gönderildi' : $labelTr)
                    : 'Gönderilmedi',
                submissionId: $submissionId,
                submittedAtLocal: $hasSubmission && null !== $row['submittedAt']
                    ? UtcInstant::formatForUser(
                        $row['submittedAt'] instanceof \DateTimeInterface
                            ? $row['submittedAt']
                            : new \DateTimeImmutable((string) $row['submittedAt']),
                        'Europe/Istanbul',
                        'd.m.Y H:i',
                    )
                    : null,
                evaluationLabelKey: $labelKey,
                evaluationLabelTr: $labelTr,
                canInspect: $hasSubmission,
            );
        }

        return $out;
    }

    /**
     * Submitted, not yet evaluated answers across every assignment the actor may evaluate right now:
     * the actor assigned it and created its definition, and still teaches the classroom in open
     * scope (active institution, classroom and academic year). Same gate as
     * {@see HomeworkTeacherEvaluationScope::canManageSubmitted()} with open scope, in SQL.
     * Two queries (count + capped rows); never selects the answer body.
     */
    public function pendingEvaluations(User $actor, int $limit): HomeworkTeacherPendingEvaluations
    {
        $total = (int) $this->pendingBase($actor)
            ->select('COUNT(s.id)')
            ->getQuery()
            ->getSingleScalarResult();
        if (0 === $total || $limit < 1) {
            return new HomeworkTeacherPendingEvaluations($total, []);
        }

        /** @var list<array{submissionId: Uuid|string, submittedAt: mixed, title: string, classroomName: string, firstName: string, lastName: string}> $rows */
        $rows = $this->pendingBase($actor)
            ->select(
                's.id AS submissionId',
                's.submittedAt AS submittedAt',
                'a.title AS title',
                'c.name AS classroomName',
                'u.firstName AS firstName',
                'u.lastName AS lastName',
            )
            ->orderBy('s.submittedAt', 'DESC')
            ->addOrderBy('s.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult();

        $out = [];
        foreach ($rows as $row) {
            $submittedAt = $row['submittedAt'] instanceof \DateTimeInterface
                ? $row['submittedAt']
                : new \DateTimeImmutable((string) $row['submittedAt'], new \DateTimeZone('UTC'));
            $out[] = new HomeworkTeacherPendingEvaluation(
                submissionId: self::uuidString($row['submissionId']),
                studentDisplayName: trim($row['firstName'].' '.$row['lastName']),
                classroomName: $row['classroomName'],
                title: $row['title'],
                submittedAtLocal: UtcInstant::formatForUser($submittedAt, 'Europe/Istanbul', 'd.m.Y H:i'),
            );
        }

        return new HomeworkTeacherPendingEvaluations($total, $out);
    }

    /**
     * Panel week view: submissions to the teacher's own open homework in [from, to), with whether each
     * already has an evaluation. Same scope as {@see pendingEvaluations()}.
     *
     * @return list<array{submitted_at: \DateTimeImmutable, evaluated: bool}>
     */
    public function submissionsBetween(User $actor, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        /** @var list<array{submittedAt: mixed, evaluationId: mixed}> $rows */
        $rows = $this->pendingBase($actor, false)
            ->select('s.submittedAt AS submittedAt', 'IDENTITY(s.currentEvaluation) AS evaluationId')
            ->andWhere('s.submittedAt >= :from')
            ->andWhere('s.submittedAt < :to')
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->setMaxResults(2000)
            ->getQuery()
            ->getArrayResult();
        $out = [];
        foreach ($rows as $row) {
            $at = $row['submittedAt'] instanceof \DateTimeInterface
                ? \DateTimeImmutable::createFromInterface($row['submittedAt'])
                : new \DateTimeImmutable((string) $row['submittedAt'], new \DateTimeZone('UTC'));
            $out[] = ['submitted_at' => $at, 'evaluated' => null !== $row['evaluationId']];
        }

        return $out;
    }

    public function submittedDetail(User $actor, Uuid $submissionId): ?HomeworkTeacherSubmissionDetail
    {
        /** @var HomeworkSubmission|null $submission */
        $submission = $this->entityManager->createQueryBuilder()
            ->select('s', 'a', 'r', 'u', 'd', 'c', 'e')
            ->from(HomeworkSubmission::class, 's')
            ->innerJoin('s.assignment', 'a')
            ->innerJoin('s.recipient', 'r')
            ->innerJoin('s.studentUser', 'u')
            ->innerJoin('a.definition', 'd')
            ->innerJoin('a.classroom', 'c')
            ->leftJoin('s.currentEvaluation', 'e')
            ->andWhere('s.id = :id')
            ->andWhere('s.status = :submitted')
            ->setParameter('id', $submissionId, 'uuid')
            ->setParameter('submitted', HomeworkSubmissionStatus::Submitted)
            ->getQuery()
            ->getOneOrNullResult();
        if (!$submission instanceof HomeworkSubmission) {
            return null;
        }
        if (!$this->scope->canManageSubmitted($actor, $submission, true)) {
            return null;
        }

        $evaluation = $submission->getCurrentEvaluation();
        $submittedAt = $submission->getSubmittedAt();
        if (null === $submittedAt) {
            return null;
        }

        $attachment = $this->attachments->findForSubmission($submission);

        return new HomeworkTeacherSubmissionDetail(
            submissionId: $submission->getId()->toRfc4122(),
            definitionId: $submission->getAssignment()->getDefinition()->getId()->toRfc4122(),
            assignmentId: $submission->getAssignment()->getId()->toRfc4122(),
            title: $submission->getAssignment()->getTitle(),
            description: $submission->getAssignment()->getDescription(),
            classroomName: $submission->getAssignment()->getClassroom()->getName(),
            studentDisplayName: trim(
                $submission->getStudentUser()->getFirstName().' '.$submission->getStudentUser()->getLastName(),
            ),
            submittedAtLocal: UtcInstant::formatForUser($submittedAt, 'Europe/Istanbul', 'd.m.Y H:i'),
            body: $submission->getBody(),
            currentEvaluationId: $evaluation?->getId()->toRfc4122(),
            evaluationLabelKey: $evaluation?->getLabel()->value,
            evaluationLabelTr: $evaluation?->getLabel()->labelTr(),
            feedback: $evaluation?->getFeedback(),
            evaluatedAtLocal: null === $evaluation
                ? null
                : UtcInstant::formatForUser($evaluation->getRecordedAt(), 'Europe/Istanbul', 'd.m.Y H:i'),
            hasPdfAttachment: null !== $attachment,
            pdfDisplayName: $attachment?->getDisplayName(),
            rubric: $submission->getAssignment()->getDefinition()->getRubric(),
            rubricScores: $evaluation?->getRubricScores(),
        );
    }

    private function pendingBase(User $actor, bool $onlyPending = true): QueryBuilder
    {
        $teaches = $this->entityManager->createQueryBuilder()
            ->select('ta.id')
            ->from(ClassroomTeacherAssignment::class, 'ta')
            ->innerJoin('ta.teacherMembership', 'tm')
            ->andWhere('ta.classroom = c')
            ->andWhere('ta.status = :teacherAssignmentStatus')
            ->andWhere('tm.user = :actor')
            ->andWhere('tm.institution = i')
            ->andWhere('tm.status = :membershipStatus')
            ->andWhere('tm.role = :teacherRole')
            ->getDQL();
        $qb = $this->entityManager->createQueryBuilder()
            ->from(HomeworkSubmission::class, 's')
            ->innerJoin('s.assignment', 'a')
            ->innerJoin('a.definition', 'd')
            ->innerJoin('a.classroom', 'c')
            ->innerJoin('c.institution', 'i')
            ->innerJoin('c.academicYear', 'y')
            ->innerJoin('s.studentUser', 'u');

        if ($onlyPending) {
            $qb->andWhere('s.currentEvaluation IS NULL');
        }

        return $qb
            ->andWhere('s.status = :submitted')
            ->andWhere('a.assignedByUser = :actor')
            ->andWhere('d.createdByUser = :actor')
            ->andWhere('i.status = :institutionStatus')
            ->andWhere('c.status = :classroomStatus')
            ->andWhere('y.status = :yearStatus')
            ->andWhere($qb->expr()->exists($teaches))
            ->setParameter('submitted', HomeworkSubmissionStatus::Submitted)
            ->setParameter('actor', $actor->getId(), 'uuid')
            ->setParameter('institutionStatus', InstitutionStatus::Active)
            ->setParameter('classroomStatus', ClassroomStatus::Active)
            ->setParameter('yearStatus', AcademicYearStatus::Active)
            ->setParameter('teacherAssignmentStatus', TeacherAssignmentStatus::Active)
            ->setParameter('membershipStatus', InstitutionMembershipStatus::Active)
            ->setParameter('teacherRole', InstitutionMembershipRole::Teacher);
    }

    private function actorSeesAssignment(User $actor, HomeworkAssignment $assignment): bool
    {
        if (!$this->scope->ownsAssignment($actor, $assignment)) {
            return false;
        }

        // Open scope: active classroom/year required for evaluate-related reads (§4.3).
        return null !== $this->teacherScope->findAssignment(
            $actor,
            $assignment->getClassroom()->getId(),
            true,
            false,
        );
    }

    private static function uuidString(Uuid|string $value): string
    {
        if ($value instanceof Uuid) {
            return $value->toRfc4122();
        }

        return 16 === \strlen($value)
            ? Uuid::fromBinary($value)->toRfc4122()
            : Uuid::fromString($value)->toRfc4122();
    }

    private static function optionalUuid(Uuid|string|null $value): ?string
    {
        if (null === $value || '' === $value) {
            return null;
        }

        return self::uuidString($value);
    }
}
