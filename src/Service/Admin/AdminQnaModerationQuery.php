<?php

declare(strict_types=1);

namespace App\Service\Admin;

use App\Dto\AdminQnaModerationDetail;
use App\Dto\AdminQnaModerationPage;
use App\Dto\AdminQnaModerationRow;
use App\Dto\AdminQnaSubjectOption;
use App\Entity\QnaAnswer;
use App\Entity\QnaQuestion;
use App\Entity\Subject;
use App\Enum\GradeLevel;
use App\Enum\QnaQuestionScope;
use App\Enum\QnaQuestionStatus;
use App\Enum\QnaQuestionVisibility;
use App\Enum\SubjectStatus;
use App\Repository\QnaAnswerRepository;
use App\Service\Qna\QnaText;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Symfony\Component\Uid\Uuid;

/**
 * SuperAdmin-only read model for Q&A moderation listing and decision detail.
 * Excludes unnecessary personal fields (student/expert emails, names, profiles).
 */
final class AdminQnaModerationQuery
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly QnaAnswerRepository $answers,
    ) {
    }

    public function listPage(
        int $requestedPage = 1,
        ?QnaQuestionVisibility $visibilityFilter = null,
        ?Uuid $subjectFilter = null,
    ): AdminQnaModerationPage {
        $countQb = $this->entityManager->createQueryBuilder()
            ->select('q.visibility AS visibility', 'COUNT(q.id) AS total')
            ->from(QnaQuestion::class, 'q')
            ->groupBy('q.visibility');

        if (null !== $subjectFilter) {
            $countQb->andWhere('IDENTITY(q.canonicalSubject) = :subjectId')
                ->setParameter('subjectId', $subjectFilter, 'uuid');
        }

        /** @var list<array{visibility: mixed, total: mixed}> $countRows */
        $countRows = $countQb->getQuery()->getArrayResult();

        $visibleCount = 0;
        $hiddenCount = 0;
        foreach ($countRows as $row) {
            $vis = $row['visibility'];
            $value = (int) $row['total'];
            if (QnaQuestionVisibility::Visible === $vis || QnaQuestionVisibility::Visible->value === $vis) {
                $visibleCount = $value;
            } elseif (QnaQuestionVisibility::Hidden === $vis || QnaQuestionVisibility::Hidden->value === $vis) {
                $hiddenCount = $value;
            }
        }
        $totalAll = $visibleCount + $hiddenCount;

        $filteredTotal = match ($visibilityFilter) {
            QnaQuestionVisibility::Visible => $visibleCount,
            QnaQuestionVisibility::Hidden => $hiddenCount,
            null => $totalAll,
        };

        $pageSize = AdminPagination::DEFAULT_PAGE_SIZE;
        $lastPage = max(1, intdiv(max(0, $filteredTotal - 1), $pageSize) + 1);
        $page = min($lastPage, AdminPagination::normalizePage($requestedPage));

        $listQb = $this->entityManager->createQueryBuilder()
            ->select(
                'q.id AS id',
                'q.visibility AS visibility',
                'q.status AS status',
                'q.gradeLevel AS gradeLevel',
                'sub.name AS canonicalSubjectName',
                'cs.name AS subjectName',
                'cu.name AS unitName',
                'ct.name AS topicName',
                'q.questionText AS questionText',
                'q.createdAt AS createdAt',
                'q.moderatedAt AS moderatedAt',
            )
            ->from(QnaQuestion::class, 'q')
            ->innerJoin('q.canonicalSubject', 'sub')
            ->innerJoin('q.catalogSubject', 'cs')
            ->innerJoin('q.catalogUnit', 'cu')
            ->innerJoin('q.catalogTopic', 'ct')
            ->orderBy('q.createdAt', 'DESC')
            ->addOrderBy('q.id', 'DESC')
            ->setFirstResult(AdminPagination::offset($page, $pageSize))
            ->setMaxResults($pageSize);

        if (null !== $visibilityFilter) {
            $listQb->andWhere('q.visibility = :visibility')
                ->setParameter('visibility', $visibilityFilter);
        }
        if (null !== $subjectFilter) {
            $listQb->andWhere('IDENTITY(q.canonicalSubject) = :subjectId')
                ->setParameter('subjectId', $subjectFilter, 'uuid');
        }

        /** @var list<array{
         *     id: mixed,
         *     visibility: mixed,
         *     status: mixed,
         *     gradeLevel: mixed,
         *     canonicalSubjectName: mixed,
         *     subjectName: mixed,
         *     unitName: mixed,
         *     topicName: mixed,
         *     questionText: mixed,
         *     createdAt: mixed,
         *     moderatedAt: mixed
         * }> $rawRows
         */
        $rawRows = $listQb->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getArrayResult();

        $rows = [];
        foreach ($rawRows as $raw) {
            $id = $raw['id'] instanceof Uuid
                ? $raw['id']->toRfc4122()
                : (\is_string($raw['id']) ? $raw['id'] : '');
            if ('' === $id) {
                continue;
            }
            $visibility = $raw['visibility'] instanceof QnaQuestionVisibility
                ? $raw['visibility']
                : (QnaQuestionVisibility::tryFrom(\is_string($raw['visibility']) ? $raw['visibility'] : '') ?? QnaQuestionVisibility::Visible);
            $status = $raw['status'] instanceof QnaQuestionStatus
                ? $raw['status']
                : (QnaQuestionStatus::tryFrom(\is_string($raw['status']) ? $raw['status'] : '') ?? QnaQuestionStatus::Pending);
            $gradeValue = $raw['gradeLevel'] instanceof GradeLevel
                ? $raw['gradeLevel']->value
                : (\is_int($raw['gradeLevel']) ? $raw['gradeLevel'] : (int) (\is_string($raw['gradeLevel']) ? $raw['gradeLevel'] : 0));
            $canonicalSubjectName = \is_string($raw['canonicalSubjectName']) ? $raw['canonicalSubjectName'] : '';
            $subjectName = \is_string($raw['subjectName']) ? $raw['subjectName'] : '';
            $unitName = \is_string($raw['unitName']) ? $raw['unitName'] : '';
            $topicName = \is_string($raw['topicName']) ? $raw['topicName'] : '';
            $questionText = \is_string($raw['questionText']) ? $raw['questionText'] : '';
            $createdAtLocal = $raw['createdAt'] instanceof \DateTimeImmutable
                ? QnaText::formatIstanbul($raw['createdAt'])
                : '';
            $moderatedAtLocal = $raw['moderatedAt'] instanceof \DateTimeImmutable
                ? QnaText::formatIstanbul($raw['moderatedAt'])
                : null;

            $rows[] = new AdminQnaModerationRow(
                id: $id,
                visibilityKey: $visibility->value,
                visibilityVariant: $visibility->badgeVariant(),
                visibilityLabel: $visibility->label(),
                answerStatusVariant: QnaQuestionStatus::Answered === $status ? 'success' : 'warning',
                answerStatusLabel: $status->label(),
                subjectName: $canonicalSubjectName,
                contextLabel: \sprintf('%d. sınıf · %s · %s · %s', $gradeValue, $subjectName, $unitName, $topicName),
                questionExcerpt: QnaText::excerpt($questionText),
                createdAtLocal: $createdAtLocal,
                moderatedAtLocal: $moderatedAtLocal,
            );
        }

        return new AdminQnaModerationPage(
            totalAll: $totalAll,
            visibleCount: $visibleCount,
            hiddenCount: $hiddenCount,
            filteredTotal: $filteredTotal,
            page: $page,
            lastPage: $lastPage,
            rows: $rows,
            subjectOptions: $this->loadSubjectOptions(),
        );
    }

    public function detail(Uuid $questionId): ?AdminQnaModerationDetail
    {
        /** @var QnaQuestion|null $question */
        $question = $this->entityManager->createQueryBuilder()
            ->select('q', 'sub', 'cs', 'cu', 'ct')
            ->from(QnaQuestion::class, 'q')
            ->innerJoin('q.canonicalSubject', 'sub')
            ->innerJoin('q.catalogSubject', 'cs')
            ->innerJoin('q.catalogUnit', 'cu')
            ->innerJoin('q.catalogTopic', 'ct')
            ->andWhere('q.id = :id')
            ->setParameter('id', $questionId, 'uuid')
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        if (!$question instanceof QnaQuestion) {
            return null;
        }

        $answer = $this->answers->findOneByQuestion($question);
        $visibility = $question->getVisibility();
        $status = $question->getStatus();

        return new AdminQnaModerationDetail(
            id: $question->getId()->toRfc4122(),
            gradeValue: $question->getGradeLevel()->value,
            subjectName: $question->getCatalogSubject()->getName(),
            canonicalSubjectName: $question->getCanonicalSubject()->getName(),
            unitName: $question->getCatalogUnit()->getName(),
            topicName: $question->getCatalogTopic()->getName(),
            scopeLabel: $question->getScope()->label(),
            visibilityKey: $visibility->value,
            visibilityVariant: $visibility->badgeVariant(),
            visibilityLabel: $visibility->label(),
            hidden: QnaQuestionVisibility::Hidden === $visibility,
            answerStatusVariant: QnaQuestionStatus::Answered === $status ? 'success' : 'warning',
            answerStatusLabel: $status->label(),
            hasAnswer: QnaQuestionStatus::Answered === $status && $answer instanceof QnaAnswer,
            moderationVersion: $question->getModerationVersion(),
            questionText: $question->getQuestionText(),
            createdAtLocal: QnaText::formatIstanbul($question->getCreatedAt()),
            answerText: $answer?->getAnswerText(),
            answeredAtLocal: $answer instanceof QnaAnswer ? QnaText::formatIstanbul($answer->getCreatedAt()) : null,
            moderationReason: $question->getModerationReason(),
            moderatedAtLocal: null !== $question->getModeratedAt() ? QnaText::formatIstanbul($question->getModeratedAt()) : null,
        );
    }

    /**
     * @return list<AdminQnaSubjectOption>
     */
    private function loadSubjectOptions(): array
    {
        /** @var list<Subject> $subjects */
        $subjects = $this->entityManager->createQueryBuilder()
            ->select('s')
            ->from(Subject::class, 's')
            ->andWhere('s.status = :activeStatus OR EXISTS (SELECT 1 FROM App\Entity\QnaQuestion q2 WHERE q2.canonicalSubject = s)')
            ->setParameter('activeStatus', SubjectStatus::Active)
            ->orderBy('s.name', 'ASC')
            ->addOrderBy('s.id', 'ASC')
            ->getQuery()
            ->getResult();

        $options = [];
        foreach ($subjects as $subject) {
            $options[] = new AdminQnaSubjectOption(
                id: $subject->getId()->toRfc4122(),
                label: $subject->getName(),
            );
        }

        return $options;
    }
}
