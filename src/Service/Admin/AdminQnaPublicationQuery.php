<?php

declare(strict_types=1);

namespace App\Service\Admin;

use App\Dto\AdminQnaPublicationDetail;
use App\Dto\AdminQnaPublicationPage;
use App\Dto\AdminQnaPublicationRow;
use App\Dto\AdminQnaPublicationSourceContext;
use App\Dto\AdminQnaPublicationSourceOption;
use App\Dto\AdminQnaSubjectOption;
use App\Entity\QnaAnswer;
use App\Entity\QnaPublicPublication;
use App\Entity\QnaQuestion;
use App\Entity\Subject;
use App\Enum\GradeLevel;
use App\Enum\QnaPublicPublicationStatus;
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
 * SuperAdmin-only read model for managing public Q&A showcase publications.
 * Excludes student and expert personal identifiers while giving editorial context.
 */
final class AdminQnaPublicationQuery
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly QnaAnswerRepository $answers,
    ) {
    }

    public function listPage(
        int $requestedPage = 1,
        ?QnaPublicPublicationStatus $statusFilter = null,
        ?Uuid $subjectFilter = null,
    ): AdminQnaPublicationPage {
        $countQb = $this->entityManager->createQueryBuilder()
            ->select('p.status AS status', 'COUNT(p.id) AS total')
            ->from(QnaPublicPublication::class, 'p')
            ->innerJoin('p.question', 'q')
            ->groupBy('p.status');

        if (null !== $subjectFilter) {
            $countQb->andWhere('IDENTITY(q.canonicalSubject) = :subjectId')
                ->setParameter('subjectId', $subjectFilter, 'uuid');
        }

        /** @var list<array{status: mixed, total: mixed}> $countRows */
        $countRows = $countQb->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getArrayResult();

        $draftCount = 0;
        $publishedCount = 0;
        $unpublishedCount = 0;
        foreach ($countRows as $row) {
            $st = $row['status'];
            $count = (int) $row['total'];
            if (QnaPublicPublicationStatus::Draft === $st || QnaPublicPublicationStatus::Draft->value === $st) {
                $draftCount = $count;
            } elseif (QnaPublicPublicationStatus::Published === $st || QnaPublicPublicationStatus::Published->value === $st) {
                $publishedCount = $count;
            } elseif (QnaPublicPublicationStatus::Unpublished === $st || QnaPublicPublicationStatus::Unpublished->value === $st) {
                $unpublishedCount = $count;
            }
        }
        $totalAll = $draftCount + $publishedCount + $unpublishedCount;

        $filteredTotal = match ($statusFilter) {
            QnaPublicPublicationStatus::Draft => $draftCount,
            QnaPublicPublicationStatus::Published => $publishedCount,
            QnaPublicPublicationStatus::Unpublished => $unpublishedCount,
            null => $totalAll,
        };

        $pageSize = AdminPagination::DEFAULT_PAGE_SIZE;
        $lastPage = max(1, intdiv(max(0, $filteredTotal - 1), $pageSize) + 1);
        $page = min($lastPage, AdminPagination::normalizePage($requestedPage));

        $listQb = $this->entityManager->createQueryBuilder()
            ->select(
                'p.id AS id',
                'p.slug AS slug',
                'p.publicTitle AS publicTitle',
                'p.status AS status',
                'p.updatedAt AS updatedAt',
                'p.publishedAt AS publishedAt',
                'q.visibility AS visibility',
                'q.gradeLevel AS gradeLevel',
                'sub.name AS canonicalSubjectName',
                'cs.name AS subjectName',
                'cu.name AS unitName',
                'ct.name AS topicName',
            )
            ->from(QnaPublicPublication::class, 'p')
            ->innerJoin('p.question', 'q')
            ->innerJoin('q.canonicalSubject', 'sub')
            ->innerJoin('q.catalogSubject', 'cs')
            ->innerJoin('q.catalogUnit', 'cu')
            ->innerJoin('q.catalogTopic', 'ct')
            ->orderBy('p.updatedAt', 'DESC')
            ->addOrderBy('p.id', 'DESC')
            ->setFirstResult(AdminPagination::offset($page, $pageSize))
            ->setMaxResults($pageSize);

        if (null !== $statusFilter) {
            $listQb->andWhere('p.status = :status')
                ->setParameter('status', $statusFilter);
        }
        if (null !== $subjectFilter) {
            $listQb->andWhere('IDENTITY(q.canonicalSubject) = :subjectId')
                ->setParameter('subjectId', $subjectFilter, 'uuid');
        }

        /** @var list<array<string, mixed>> $rawRows */
        $rawRows = $listQb->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getArrayResult();

        $rows = [];
        foreach ($rawRows as $raw) {
            $id = $this->uuidToString($raw['id'] ?? null);
            if ('' === $id) {
                continue;
            }
            $status = $raw['status'] instanceof QnaPublicPublicationStatus
                ? $raw['status']
                : (QnaPublicPublicationStatus::tryFrom(\is_string($raw['status']) ? $raw['status'] : '') ?? QnaPublicPublicationStatus::Draft);
            $visibility = $raw['visibility'] instanceof QnaQuestionVisibility
                ? $raw['visibility']
                : (QnaQuestionVisibility::tryFrom(\is_string($raw['visibility']) ? $raw['visibility'] : '') ?? QnaQuestionVisibility::Visible);
            $gradeValue = $raw['gradeLevel'] instanceof GradeLevel
                ? $raw['gradeLevel']->value
                : (\is_int($raw['gradeLevel']) ? $raw['gradeLevel'] : (int) (\is_string($raw['gradeLevel']) ? $raw['gradeLevel'] : 0));

            $rows[] = new AdminQnaPublicationRow(
                id: $id,
                slug: \is_string($raw['slug']) ? $raw['slug'] : '',
                publicTitle: \is_string($raw['publicTitle']) ? $raw['publicTitle'] : '',
                statusKey: $status->value,
                statusVariant: $status->badgeVariant(),
                statusLabel: $status->label(),
                sourceVisibilityKey: $visibility->value,
                sourceVisibilityVariant: $visibility->badgeVariant(),
                sourceVisibilityLabel: $visibility->label(),
                subjectName: \is_string($raw['canonicalSubjectName']) ? $raw['canonicalSubjectName'] : '',
                contextLabel: \sprintf(
                    '%d. sınıf · %s · %s · %s',
                    $gradeValue,
                    \is_string($raw['subjectName']) ? $raw['subjectName'] : '',
                    \is_string($raw['unitName']) ? $raw['unitName'] : '',
                    \is_string($raw['topicName']) ? $raw['topicName'] : '',
                ),
                updatedAtLocal: $raw['updatedAt'] instanceof \DateTimeImmutable ? QnaText::formatIstanbul($raw['updatedAt']) : '',
                publishedAtLocal: $raw['publishedAt'] instanceof \DateTimeImmutable ? QnaText::formatIstanbul($raw['publishedAt']) : null,
            );
        }

        return new AdminQnaPublicationPage(
            totalAll: $totalAll,
            draftCount: $draftCount,
            publishedCount: $publishedCount,
            unpublishedCount: $unpublishedCount,
            filteredTotal: $filteredTotal,
            page: $page,
            lastPage: $lastPage,
            rows: $rows,
            eligibleSources: $this->listEligibleSources(),
            subjectOptions: $this->loadSubjectOptions(),
        );
    }

    /**
     * @return list<AdminQnaPublicationSourceOption>
     */
    public function listEligibleSources(int $limit = 100): array
    {
        /** @var list<array<string, mixed>> $rawRows */
        $rawRows = $this->entityManager->createQueryBuilder()
            ->select(
                'q.id AS id',
                'q.gradeLevel AS gradeLevel',
                'sub.name AS canonicalSubjectName',
                'cs.name AS subjectName',
                'cu.name AS unitName',
                'ct.name AS topicName',
                'q.questionText AS questionText',
                'a.createdAt AS answeredAt',
            )
            ->from(QnaQuestion::class, 'q')
            ->innerJoin('q.canonicalSubject', 'sub')
            ->innerJoin('q.catalogSubject', 'cs')
            ->innerJoin('q.catalogUnit', 'cu')
            ->innerJoin('q.catalogTopic', 'ct')
            ->innerJoin(QnaAnswer::class, 'a', 'WITH', 'a.question = q')
            ->andWhere('q.scope = :scope')
            ->andWhere('q.visibility = :visibility')
            ->andWhere('q.status = :status')
            ->andWhere('NOT EXISTS (SELECT 1 FROM App\Entity\QnaPublicPublication p2 WHERE p2.question = q)')
            ->setParameter('scope', QnaQuestionScope::Platform)
            ->setParameter('visibility', QnaQuestionVisibility::Visible)
            ->setParameter('status', QnaQuestionStatus::Answered)
            ->orderBy('a.createdAt', 'DESC')
            ->addOrderBy('q.id', 'DESC')
            ->setMaxResults(max(1, $limit))
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getArrayResult();

        $options = [];
        foreach ($rawRows as $raw) {
            $id = $this->uuidToString($raw['id'] ?? null);
            if ('' === $id) {
                continue;
            }
            $gradeValue = $raw['gradeLevel'] instanceof GradeLevel
                ? $raw['gradeLevel']->value
                : (\is_int($raw['gradeLevel']) ? $raw['gradeLevel'] : (int) (\is_string($raw['gradeLevel']) ? $raw['gradeLevel'] : 0));

            $options[] = new AdminQnaPublicationSourceOption(
                questionId: $id,
                gradeValue: $gradeValue,
                subjectName: \is_string($raw['canonicalSubjectName']) ? $raw['canonicalSubjectName'] : '',
                contextLabel: \sprintf(
                    '%d. sınıf · %s · %s · %s',
                    $gradeValue,
                    \is_string($raw['subjectName']) ? $raw['subjectName'] : '',
                    \is_string($raw['unitName']) ? $raw['unitName'] : '',
                    \is_string($raw['topicName']) ? $raw['topicName'] : '',
                ),
                answeredAtLocal: $raw['answeredAt'] instanceof \DateTimeImmutable ? QnaText::formatIstanbul($raw['answeredAt']) : '',
                questionExcerpt: QnaText::excerpt(\is_string($raw['questionText']) ? $raw['questionText'] : ''),
            );
        }

        return $options;
    }

    public function findPublicationIdByQuestion(Uuid $questionId): ?string
    {
        $row = $this->entityManager->createQueryBuilder()
            ->select('p.id AS id')
            ->from(QnaPublicPublication::class, 'p')
            ->andWhere('IDENTITY(p.question) = :qid')
            ->setParameter('qid', $questionId, 'uuid')
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        $id = \is_array($row) ? $this->uuidToString($row['id'] ?? null) : '';

        return '' !== $id ? $id : null;
    }

    public function findSourceContext(Uuid $questionId): ?AdminQnaPublicationSourceContext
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

        return $this->buildSourceContext($question);
    }

    public function detail(Uuid $publicationId): ?AdminQnaPublicationDetail
    {
        /** @var QnaPublicPublication|null $publication */
        $publication = $this->entityManager->createQueryBuilder()
            ->select('p', 'q', 'sub', 'cs', 'cu', 'ct')
            ->from(QnaPublicPublication::class, 'p')
            ->innerJoin('p.question', 'q')
            ->innerJoin('q.canonicalSubject', 'sub')
            ->innerJoin('q.catalogSubject', 'cs')
            ->innerJoin('q.catalogUnit', 'cu')
            ->innerJoin('q.catalogTopic', 'ct')
            ->andWhere('p.id = :id')
            ->setParameter('id', $publicationId, 'uuid')
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        if (!$publication instanceof QnaPublicPublication) {
            return null;
        }

        $source = $this->buildSourceContext($publication->getQuestion());
        $status = $publication->getStatus();

        return new AdminQnaPublicationDetail(
            id: $publication->getId()->toRfc4122(),
            slug: $publication->getSlug(),
            publicTitle: $publication->getPublicTitle(),
            publicQuestionText: $publication->getPublicQuestionText(),
            publicAnswerText: $publication->getPublicAnswerText(),
            statusKey: $status->value,
            statusVariant: $status->badgeVariant(),
            statusLabel: $status->label(),
            canPublish: $status->canPublish() && $source->eligibleForPublish,
            canUnpublish: $status->canUnpublish(),
            version: $publication->getVersion(),
            createdAtLocal: QnaText::formatIstanbul($publication->getCreatedAt()),
            updatedAtLocal: QnaText::formatIstanbul($publication->getUpdatedAt()),
            publishedAtLocal: null !== $publication->getPublishedAt() ? QnaText::formatIstanbul($publication->getPublishedAt()) : null,
            unpublishedAtLocal: null !== $publication->getUnpublishedAt() ? QnaText::formatIstanbul($publication->getUnpublishedAt()) : null,
            source: $source,
        );
    }

    private function buildSourceContext(QnaQuestion $question): AdminQnaPublicationSourceContext
    {
        $answer = $this->answers->findOneByQuestion($question);
        $visibility = $question->getVisibility();
        $answerStatus = $question->getStatus();

        $eligible = QnaQuestionScope::Platform === $question->getScope()
            && QnaQuestionVisibility::Visible === $visibility
            && QnaQuestionStatus::Answered === $answerStatus
            && $answer instanceof QnaAnswer;

        return new AdminQnaPublicationSourceContext(
            questionId: $question->getId()->toRfc4122(),
            visibilityKey: $visibility->value,
            visibilityVariant: $visibility->badgeVariant(),
            visibilityLabel: $visibility->label(),
            answerStatusKey: $answerStatus->value,
            answerStatusVariant: QnaQuestionStatus::Answered === $answerStatus ? 'success' : 'warning',
            answerStatusLabel: $answerStatus->label(),
            scopeLabel: $question->getScope()->label(),
            gradeValue: $question->getGradeLevel()->value,
            canonicalSubjectName: $question->getCanonicalSubject()->getName(),
            subjectName: $question->getCatalogSubject()->getName(),
            unitName: $question->getCatalogUnit()->getName(),
            topicName: $question->getCatalogTopic()->getName(),
            questionText: $question->getQuestionText(),
            answerText: $answer?->getAnswerText(),
            createdAtLocal: QnaText::formatIstanbul($question->getCreatedAt()),
            answeredAtLocal: $answer instanceof QnaAnswer ? QnaText::formatIstanbul($answer->getCreatedAt()) : null,
            eligibleForPublish: $eligible,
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
            ->andWhere('s.status = :activeStatus OR EXISTS (SELECT 1 FROM App\Entity\QnaQuestion q2 JOIN App\Entity\QnaPublicPublication p2 WITH p2.question = q2 WHERE q2.canonicalSubject = s)')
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

    private function uuidToString(mixed $value): string
    {
        return match (true) {
            $value instanceof Uuid => $value->toRfc4122(),
            \is_string($value) && 16 === \strlen($value) => Uuid::fromBinary($value)->toRfc4122(),
            \is_string($value) => $value,
            default => '',
        };
    }
}
