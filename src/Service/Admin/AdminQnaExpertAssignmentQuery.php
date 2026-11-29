<?php

declare(strict_types=1);

namespace App\Service\Admin;

use App\Dto\AdminQnaExpertAssignmentPage;
use App\Dto\AdminQnaExpertAssignmentRow;
use App\Dto\AdminQnaExpertOption;
use App\Dto\AdminQnaSubjectOption;
use App\Entity\CatalogSubject;
use App\Entity\QnaExpertSubjectAssignment;
use App\Entity\Subject;
use App\Entity\User;
use App\Enum\CatalogPublicationStatus;
use App\Enum\QnaExpertSubjectAssignmentStatus;
use App\Enum\SubjectStatus;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Service\Qna\QnaText;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;

/**
 * SuperAdmin read model for managing platform Q&A expert–subject assignments.
 */
final class AdminQnaExpertAssignmentQuery
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function loadPage(): AdminQnaExpertAssignmentPage
    {
        /** @var list<QnaExpertSubjectAssignment> $activeAssignments */
        $activeAssignments = $this->entityManager->createQueryBuilder()
            ->select('a', 'exp', 'sub', 'ab')
            ->from(QnaExpertSubjectAssignment::class, 'a')
            ->innerJoin('a.expert', 'exp')
            ->innerJoin('a.canonicalSubject', 'sub')
            ->innerJoin('a.assignedBy', 'ab')
            ->andWhere('a.status = :activeStatus')
            ->setParameter('activeStatus', QnaExpertSubjectAssignmentStatus::Active)
            ->orderBy('a.assignedAt', 'DESC')
            ->addOrderBy('a.id', 'DESC')
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        /** @var list<Subject> $activeSubjects */
        $activeSubjects = $this->entityManager->createQueryBuilder()
            ->select('s')
            ->from(Subject::class, 's')
            ->andWhere('s.status = :activeStatus')
            ->setParameter('activeStatus', SubjectStatus::Active)
            ->orderBy('s.name', 'ASC')
            ->addOrderBy('s.id', 'ASC')
            ->getQuery()
            ->getResult();

        $allSubjectIds = [];
        foreach ($activeAssignments as $assignment) {
            $sub = $assignment->getCanonicalSubject();
            $allSubjectIds[$sub->getId()->toRfc4122()] = $sub;
        }
        foreach ($activeSubjects as $sub) {
            $allSubjectIds[$sub->getId()->toRfc4122()] = $sub;
        }
        $subjectLabels = $this->buildSubjectLabels(array_values($allSubjectIds));

        $rows = [];
        foreach ($activeAssignments as $assignment) {
            $expert = $assignment->getExpert();
            $assignedBy = $assignment->getAssignedBy();
            $subjectId = $assignment->getCanonicalSubject()->getId()->toRfc4122();
            $rows[] = new AdminQnaExpertAssignmentRow(
                id: $assignment->getId()->toRfc4122(),
                expertFullName: trim($expert->getFirstName().' '.$expert->getLastName()),
                expertEmail: $expert->getEmail(),
                subjectLabel: $subjectLabels[$subjectId] ?? $assignment->getCanonicalSubject()->getName(),
                statusLabel: 'Etkin',
                assignedAtLocal: QnaText::formatIstanbul($assignment->getAssignedAt()),
                assignedByName: trim($assignedBy->getFirstName().' '.$assignedBy->getLastName()),
            );
        }

        /** @var list<User> $candidateExperts */
        $candidateExperts = $this->entityManager->createQueryBuilder()
            ->select('u')
            ->from(User::class, 'u')
            ->andWhere('u.status = :activeStatus')
            ->andWhere('u.emailVerifiedAt IS NOT NULL')
            ->andWhere('u.globalRoles LIKE :expertRole')
            ->setParameter('activeStatus', UserStatus::Active)
            ->setParameter('expertRole', '%"'.UserRole::ExpertTeacher->value.'"%')
            ->orderBy('u.firstName', 'ASC')
            ->addOrderBy('u.lastName', 'ASC')
            ->addOrderBy('u.email', 'ASC')
            ->getQuery()
            ->getResult();

        $expertOptions = [];
        foreach ($candidateExperts as $expert) {
            if (!\in_array(UserRole::ExpertTeacher->value, $expert->getRoles(), true)) {
                continue;
            }
            $expertOptions[] = new AdminQnaExpertOption(
                id: $expert->getId()->toRfc4122(),
                label: \sprintf(
                    '%s (%s)',
                    trim($expert->getFirstName().' '.$expert->getLastName()),
                    $expert->getEmail(),
                ),
            );
        }

        $subjectOptions = [];
        foreach ($activeSubjects as $sub) {
            $id = $sub->getId()->toRfc4122();
            $subjectOptions[] = new AdminQnaSubjectOption(
                id: $id,
                label: $subjectLabels[$id] ?? $sub->getName(),
            );
        }

        return new AdminQnaExpertAssignmentPage(
            assignments: $rows,
            expertOptions: $expertOptions,
            subjectOptions: $subjectOptions,
        );
    }

    /**
     * @param list<Subject> $subjects
     *
     * @return array<string, string>
     */
    private function buildSubjectLabels(array $subjects): array
    {
        if ([] === $subjects) {
            return [];
        }

        /** @var list<CatalogSubject> $catalogSubjects */
        $catalogSubjects = $this->entityManager->createQueryBuilder()
            ->select('cs')
            ->from(CatalogSubject::class, 'cs')
            ->andWhere('cs.canonicalSubject IS NOT NULL')
            ->andWhere('cs.status = :published')
            ->setParameter('published', CatalogPublicationStatus::Published)
            ->orderBy('cs.gradeLevel', 'ASC')
            ->addOrderBy('cs.position', 'ASC')
            ->addOrderBy('cs.name', 'ASC')
            ->getQuery()
            ->getResult();

        /** @var array<string, list<string>> $mappedDescriptions */
        $mappedDescriptions = [];
        foreach ($catalogSubjects as $cs) {
            $canonical = $cs->getCanonicalSubject();
            if (!$canonical instanceof Subject) {
                continue;
            }
            $key = $canonical->getId()->toRfc4122();
            $mappedDescriptions[$key] ??= [];
            $desc = \sprintf('%s (%d. sınıf)', $cs->getName(), $cs->getGradeLevel()->value);
            if (!\in_array($desc, $mappedDescriptions[$key], true)) {
                $mappedDescriptions[$key][] = $desc;
            }
        }

        $labels = [];
        foreach ($subjects as $subject) {
            $key = $subject->getId()->toRfc4122();
            $base = $subject->getName();
            $mapped = $mappedDescriptions[$key] ?? [];
            if ([] === $mapped) {
                $labels[$key] = $base;
                continue;
            }
            $preview = \array_slice($mapped, 0, 2);
            $suffix = implode(', ', $preview);
            if (\count($mapped) > 2) {
                $suffix .= ', ...';
            }
            if (1 === \count($mapped) && mb_strtolower($base) === mb_strtolower($this->stripGrade($mapped[0]))) {
                $labels[$key] = $mapped[0];
                continue;
            }
            $labels[$key] = $base.' — '.$suffix;
        }

        return $labels;
    }

    private function stripGrade(string $label): string
    {
        $pos = mb_strrpos($label, ' (');

        return false === $pos ? $label : mb_substr($label, 0, $pos);
    }
}
