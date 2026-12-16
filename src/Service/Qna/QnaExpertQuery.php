<?php

declare(strict_types=1);

namespace App\Service\Qna;

use App\Dto\QnaExpertQuestionDetail;
use App\Dto\QnaExpertQuestionSummary;
use App\Dto\QnaExpertScopeDecision;
use App\Entity\QnaAnswer;
use App\Entity\QnaQuestion;
use App\Entity\Subject;
use App\Entity\User;
use App\Enum\QnaQuestionScope;
use App\Enum\QnaQuestionStatus;
use App\Enum\QnaQuestionVisibility;
use App\Repository\QnaAnswerRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\Uid\Uuid;

/**
 * Scope-filtered Q&A read queries for expert teachers.
 */
final class QnaExpertQuery
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly QnaExpertScopeResolverInterface $scopeResolver,
        private readonly QnaAnswerRepository $answers,
    ) {
    }

    /**
     * @return array{
     *     scope: QnaExpertScopeDecision,
     *     assigned_subjects: list<string>,
     *     rows: list<QnaExpertQuestionSummary>,
     *     pending_count: int,
     *     answered_count: int
     * }
     */
    public function listForExpert(User $actor, string $statusFilter = 'pending', ?int $limit = null): array
    {
        $scope = $this->scopeResolver->resolve($actor);
        if (!$scope->hasAuthorizedSubjects()) {
            return [
                'scope' => $scope,
                'assigned_subjects' => [],
                'rows' => [],
                'pending_count' => 0,
                'answered_count' => 0,
            ];
        }

        $subjectIds = $scope->subjectIds;
        if ([] === $subjectIds) {
            return [
                'scope' => $scope,
                'assigned_subjects' => [],
                'rows' => [],
                'pending_count' => 0,
                'answered_count' => 0,
            ];
        }
        $assignedSubjects = $this->loadAssignedSubjectNames($subjectIds);
        $targetStatus = 'answered' === $statusFilter ? QnaQuestionStatus::Answered : QnaQuestionStatus::Pending;

        $countQb = $this->entityManager->createQueryBuilder()
            ->select('q.status AS status', 'COUNT(q.id) AS total')
            ->from(QnaQuestion::class, 'q')
            ->andWhere('q.scope = :scope')
            ->andWhere('q.visibility = :visible')
            ->setParameter('scope', QnaQuestionScope::Platform)
            ->setParameter('visible', QnaQuestionVisibility::Visible)
            ->groupBy('q.status');
        $this->applySubjectScope($countQb, $subjectIds);

        /** @var list<array{status: mixed, total: mixed}> $countRows */
        $countRows = $countQb->getQuery()->getArrayResult();

        $pendingCount = 0;
        $answeredCount = 0;
        foreach ($countRows as $countRow) {
            $status = $countRow['status'];
            $value = (int) $countRow['total'];
            if (QnaQuestionStatus::Pending === $status || QnaQuestionStatus::Pending->value === $status) {
                $pendingCount = $value;
            } elseif (QnaQuestionStatus::Answered === $status || QnaQuestionStatus::Answered->value === $status) {
                $answeredCount = $value;
            }
        }

        $listQb = $this->entityManager->createQueryBuilder()
            ->select('q', 'cs', 'cu', 'ct')
            ->from(QnaQuestion::class, 'q')
            ->innerJoin('q.catalogSubject', 'cs')
            ->innerJoin('q.catalogUnit', 'cu')
            ->innerJoin('q.catalogTopic', 'ct')
            ->andWhere('q.scope = :scope')
            ->andWhere('q.visibility = :visible')
            ->andWhere('q.status = :status')
            ->setParameter('scope', QnaQuestionScope::Platform)
            ->setParameter('visible', QnaQuestionVisibility::Visible)
            ->setParameter('status', $targetStatus)
            ->orderBy('q.createdAt', 'DESC')
            ->addOrderBy('q.id', 'DESC');
        $this->applySubjectScope($listQb, $subjectIds);
        if (null !== $limit) {
            $listQb->setMaxResults(max(1, $limit));
        }

        /** @var list<QnaQuestion> $rows */
        $rows = $listQb->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();

        $summaries = [];
        foreach ($rows as $row) {
            $summaries[] = new QnaExpertQuestionSummary(
                $row->getId()->toRfc4122(),
                $row->getGradeLevel()->value,
                $row->getCatalogSubject()->getName(),
                $row->getCatalogUnit()->getName(),
                $row->getCatalogTopic()->getName(),
                \sprintf(
                    '%d. sınıf · %s · %s · %s',
                    $row->getGradeLevel()->value,
                    $row->getCatalogSubject()->getName(),
                    $row->getCatalogUnit()->getName(),
                    $row->getCatalogTopic()->getName(),
                ),
                $row->getScope()->label(),
                $row->getStatus()->tone(),
                $row->getStatus()->label(),
                QnaText::excerpt($row->getQuestionText()),
                QnaText::formatIstanbul($row->getCreatedAt()),
            );
        }

        return [
            'scope' => $scope,
            'assigned_subjects' => $assignedSubjects,
            'rows' => $summaries,
            'pending_count' => $pendingCount,
            'answered_count' => $answeredCount,
        ];
    }

    public function detailForExpert(User $actor, Uuid $questionId): ?QnaExpertQuestionDetail
    {
        /** @var QnaQuestion|null $question */
        $question = $this->entityManager->createQueryBuilder()
            ->select('q', 'cs', 'cu', 'ct', 'sub')
            ->from(QnaQuestion::class, 'q')
            ->innerJoin('q.catalogSubject', 'cs')
            ->innerJoin('q.catalogUnit', 'cu')
            ->innerJoin('q.catalogTopic', 'ct')
            ->innerJoin('q.canonicalSubject', 'sub')
            ->andWhere('q.id = :id')
            ->setParameter('id', $questionId, 'uuid')
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        if (!$question instanceof QnaQuestion || !$this->scopeResolver->canAccessQuestion($actor, $question)) {
            return null;
        }

        $answer = $this->answers->findOneByQuestion($question);

        return new QnaExpertQuestionDetail(
            $question->getId()->toRfc4122(),
            $question->getGradeLevel()->value,
            $question->getCatalogSubject()->getName(),
            $question->getCatalogUnit()->getName(),
            $question->getCatalogTopic()->getName(),
            $question->getScope()->label(),
            $question->getStatus()->tone(),
            $question->getStatus()->label(),
            QnaQuestionStatus::Pending === $question->getStatus() && !$answer instanceof QnaAnswer,
            $question->getQuestionText(),
            QnaText::formatIstanbul($question->getCreatedAt()),
            $answer?->getAnswerText(),
            $answer instanceof QnaAnswer ? QnaText::formatIstanbul($answer->getCreatedAt()) : null,
        );
    }

    /**
     * @param non-empty-list<Uuid> $subjectIds
     */
    private function applySubjectScope(QueryBuilder $qb, array $subjectIds): void
    {
        $or = $qb->expr()->orX();
        foreach ($subjectIds as $index => $subjectId) {
            $param = 'subjectId_'.$index;
            $or->add('IDENTITY(q.canonicalSubject) = :'.$param);
            $qb->setParameter($param, $subjectId, 'uuid');
        }
        $qb->andWhere($or);
    }

    /**
     * @param non-empty-list<Uuid> $subjectIds
     *
     * @return list<string>
     */
    private function loadAssignedSubjectNames(array $subjectIds): array
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('s')
            ->from(Subject::class, 's')
            ->orderBy('s.name', 'ASC');

        $or = $qb->expr()->orX();
        foreach ($subjectIds as $index => $subjectId) {
            $param = 'subId_'.$index;
            $or->add('s.id = :'.$param);
            $qb->setParameter($param, $subjectId, 'uuid');
        }
        $qb->andWhere($or);

        /** @var list<Subject> $subjects */
        $subjects = $qb->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();
        $names = [];
        foreach ($subjects as $subject) {
            $names[] = $subject->getName();
        }

        return $names;
    }
}
