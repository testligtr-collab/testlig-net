<?php

declare(strict_types=1);

namespace App\Service\Admin;

use App\Dto\AdminQnaOverviewPage;
use App\Dto\AdminQnaOverviewRow;
use App\Entity\QnaQuestion;
use App\Enum\GradeLevel;
use App\Enum\QnaQuestionScope;
use App\Enum\QnaQuestionStatus;
use App\Service\Qna\QnaText;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Privacy-safe read-only query for the SuperAdmin Q&A section overview.
 * Selects only status, scope, curriculum context, and timestamps (never student identity or text).
 */
final class AdminQnaOverviewQuery
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function overview(int $requestedPage = 1, ?string $statusFilter = null): AdminQnaOverviewPage
    {
        /** @var list<array{status: mixed, total: mixed}> $countRows */
        $countRows = $this->entityManager->createQueryBuilder()
            ->select('q.status AS status', 'COUNT(q.id) AS total')
            ->from(QnaQuestion::class, 'q')
            ->groupBy('q.status')
            ->getQuery()
            ->getArrayResult();

        $pendingCount = 0;
        $answeredCount = 0;
        foreach ($countRows as $row) {
            $status = $row['status'];
            $value = (int) $row['total'];
            if (QnaQuestionStatus::Pending === $status || QnaQuestionStatus::Pending->value === $status) {
                $pendingCount = $value;
            } elseif (QnaQuestionStatus::Answered === $status || QnaQuestionStatus::Answered->value === $status) {
                $answeredCount = $value;
            }
        }
        $totalAll = $pendingCount + $answeredCount;

        $selectedStatus = match ($statusFilter) {
            QnaQuestionStatus::Pending->value => QnaQuestionStatus::Pending,
            QnaQuestionStatus::Answered->value => QnaQuestionStatus::Answered,
            default => null,
        };
        $filteredTotal = match ($selectedStatus) {
            QnaQuestionStatus::Pending => $pendingCount,
            QnaQuestionStatus::Answered => $answeredCount,
            null => $totalAll,
        };

        $pageSize = AdminPagination::DEFAULT_PAGE_SIZE;
        $lastPage = max(1, intdiv(max(0, $filteredTotal - 1), $pageSize) + 1);
        $page = min($lastPage, AdminPagination::normalizePage($requestedPage));

        $qb = $this->entityManager->createQueryBuilder()
            ->select(
                'q.status AS status',
                'q.scope AS scope',
                'q.gradeLevel AS gradeLevel',
                'cs.name AS subjectName',
                'cu.name AS unitName',
                'ct.name AS topicName',
                'q.createdAt AS createdAt',
                'q.answeredAt AS answeredAt',
            )
            ->from(QnaQuestion::class, 'q')
            ->innerJoin('q.catalogSubject', 'cs')
            ->innerJoin('q.catalogUnit', 'cu')
            ->innerJoin('q.catalogTopic', 'ct')
            ->orderBy('q.createdAt', 'DESC')
            ->addOrderBy('q.id', 'DESC')
            ->setFirstResult(AdminPagination::offset($page, $pageSize))
            ->setMaxResults($pageSize);

        if (null !== $selectedStatus) {
            $qb->andWhere('q.status = :status')->setParameter('status', $selectedStatus);
        }

        /** @var list<array{status: mixed, scope: mixed, gradeLevel: mixed, subjectName: mixed, unitName: mixed, topicName: mixed, createdAt: mixed, answeredAt: mixed}> $rawRows */
        $rawRows = $qb->getQuery()->getArrayResult();

        $rows = [];
        foreach ($rawRows as $raw) {
            $status = $raw['status'] instanceof QnaQuestionStatus
                ? $raw['status']
                : (QnaQuestionStatus::tryFrom(\is_string($raw['status']) ? $raw['status'] : '') ?? QnaQuestionStatus::Pending);
            $scope = $raw['scope'] instanceof QnaQuestionScope
                ? $raw['scope']
                : (QnaQuestionScope::tryFrom(\is_string($raw['scope']) ? $raw['scope'] : '') ?? QnaQuestionScope::Platform);
            $gradeValue = $raw['gradeLevel'] instanceof GradeLevel
                ? $raw['gradeLevel']->value
                : (\is_int($raw['gradeLevel']) ? $raw['gradeLevel'] : (int) (\is_string($raw['gradeLevel']) ? $raw['gradeLevel'] : 0));
            $subjectName = \is_string($raw['subjectName']) ? $raw['subjectName'] : '';
            $unitName = \is_string($raw['unitName']) ? $raw['unitName'] : '';
            $topicName = \is_string($raw['topicName']) ? $raw['topicName'] : '';
            $createdAt = $raw['createdAt'] instanceof \DateTimeImmutable
                ? QnaText::formatIstanbul($raw['createdAt'])
                : '';
            $answeredAt = $raw['answeredAt'] instanceof \DateTimeImmutable
                ? QnaText::formatIstanbul($raw['answeredAt'])
                : null;

            $rows[] = new AdminQnaOverviewRow(
                $status->tone(),
                $status->label(),
                $scope->label(),
                \sprintf('%d. sınıf · %s · %s · %s', $gradeValue, $subjectName, $unitName, $topicName),
                $createdAt,
                $answeredAt,
            );
        }

        return new AdminQnaOverviewPage(
            $totalAll,
            $pendingCount,
            $answeredCount,
            $page,
            $lastPage,
            $rows,
        );
    }
}
