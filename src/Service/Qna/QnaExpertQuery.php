<?php

declare(strict_types=1);

namespace App\Service\Qna;

use App\Dto\QnaExpertQuestionDetail;
use App\Dto\QnaExpertQuestionSummary;
use App\Dto\QnaExpertScopeDecision;
use App\Entity\QnaAnswer;
use App\Entity\QnaQuestion;
use App\Entity\User;
use App\Enum\QnaQuestionScope;
use App\Enum\QnaQuestionStatus;
use App\Repository\QnaAnswerRepository;
use Doctrine\ORM\EntityManagerInterface;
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
     *     rows: list<QnaExpertQuestionSummary>,
     *     pending_count: int,
     *     answered_count: int
     * }
     */
    public function listForExpert(User $actor, string $statusFilter = 'pending'): array
    {
        $scope = $this->scopeResolver->resolve($actor);
        if (!$scope->hasAuthorizedSubjects()) {
            return [
                'scope' => $scope,
                'rows' => [],
                'pending_count' => 0,
                'answered_count' => 0,
            ];
        }

        $subjectIds = $scope->subjectIds;
        $targetStatus = 'answered' === $statusFilter ? QnaQuestionStatus::Answered : QnaQuestionStatus::Pending;

        /** @var list<array{status: mixed, total: mixed}> $countRows */
        $countRows = $this->entityManager->createQueryBuilder()
            ->select('q.status AS status', 'COUNT(q.id) AS total')
            ->from(QnaQuestion::class, 'q')
            ->andWhere('q.scope = :scope')
            ->andWhere('IDENTITY(q.canonicalSubject) IN (:subjectIds)')
            ->setParameter('scope', QnaQuestionScope::Platform)
            ->setParameter('subjectIds', $subjectIds)
            ->groupBy('q.status')
            ->getQuery()
            ->getArrayResult();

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

        /** @var list<QnaQuestion> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('q', 'cs', 'cu', 'ct')
            ->from(QnaQuestion::class, 'q')
            ->innerJoin('q.catalogSubject', 'cs')
            ->innerJoin('q.catalogUnit', 'cu')
            ->innerJoin('q.catalogTopic', 'ct')
            ->andWhere('q.scope = :scope')
            ->andWhere('q.status = :status')
            ->andWhere('IDENTITY(q.canonicalSubject) IN (:subjectIds)')
            ->setParameter('scope', QnaQuestionScope::Platform)
            ->setParameter('status', $targetStatus)
            ->setParameter('subjectIds', $subjectIds)
            ->orderBy('q.createdAt', 'DESC')
            ->addOrderBy('q.id', 'DESC')
            ->getQuery()
            ->getResult();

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
}
