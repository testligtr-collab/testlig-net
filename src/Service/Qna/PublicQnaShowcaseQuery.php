<?php

declare(strict_types=1);

namespace App\Service\Qna;

use App\Dto\PublicQnaShowcaseCard;
use App\Dto\PublicQnaShowcaseDetail;
use App\Dto\PublicQnaShowcasePage;
use App\Dto\PublicQnaSubjectFilterOption;
use App\Entity\QnaPublicPublication;
use App\Enum\GradeLevel;
use App\Enum\QnaPublicPublicationStatus;
use App\Enum\QnaQuestionScope;
use App\Enum\QnaQuestionStatus;
use App\Enum\QnaQuestionVisibility;
use App\Service\Admin\AdminPagination;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;

/**
 * Anonymous/public visitor read model for /soru-cevap showcase.
 *
 * Security & privacy invariants:
 * - List, pagination count, subject filter options, and detail share the exact same
 *   publishability predicate (Published + source Visible + Answered + Platform).
 * - Projects only editorial text and curriculum/subject labels; never selects or passes
 *   source question UUIDs, student/expert IDs, institution details, private texts, or
 *   moderation metadata.
 */
final class PublicQnaShowcaseQuery
{
    public const PAGE_SIZE = 12;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Reads current publishable rows directly from database state.
     *
     * @phpstan-impure
     */
    /**
     * @param 'new'|'old' $sort
     */
    public function listPublished(int $requestedPage = 1, ?string $subjectSlug = null, ?GradeLevel $grade = null, string $search = '', string $sort = 'new'): PublicQnaShowcasePage
    {
        $search = mb_substr(trim($search), 0, 80);
        $like = '' === $search ? null : '%'.addcslashes($search, '%_\\').'%';
        $normalizedSubjectSlug = null !== $subjectSlug && '' !== trim($subjectSlug)
            ? mb_strtolower(trim($subjectSlug), 'UTF-8')
            : null;

        $countQb = $this->entityManager->createQueryBuilder()
            ->select('COUNT(p.id)')
            ->from(QnaPublicPublication::class, 'p')
            ->innerJoin('p.question', 'q')
            ->innerJoin('q.canonicalSubject', 'sub');
        $this->applyPublishableScope($countQb);

        if (null !== $normalizedSubjectSlug) {
            $countQb->andWhere('sub.slug = :subjectSlug')
                ->setParameter('subjectSlug', $normalizedSubjectSlug);
        }
        $this->applyShowcaseFilters($countQb, $grade, $like);

        $total = (int) $countQb->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getSingleScalarResult();

        $lastPage = max(1, intdiv(max(0, $total - 1), self::PAGE_SIZE) + 1);
        $page = min($lastPage, AdminPagination::normalizePage($requestedPage));

        $listQb = $this->entityManager->createQueryBuilder()
            ->select(
                'p.slug AS slug',
                'p.publicTitle AS publicTitle',
                'p.publicQuestionText AS publicQuestionText',
                'p.publishedAt AS publishedAt',
                'q.gradeLevel AS gradeLevel',
                'sub.name AS subjectName',
                'sub.slug AS subjectSlug',
                'ct.name AS topicName',
            )
            ->from(QnaPublicPublication::class, 'p')
            ->innerJoin('p.question', 'q')
            ->innerJoin('q.canonicalSubject', 'sub')
            ->innerJoin('q.catalogTopic', 'ct')
            ->orderBy('p.publishedAt', 'old' === $sort ? 'ASC' : 'DESC')
            ->addOrderBy('p.id', 'old' === $sort ? 'ASC' : 'DESC')
            ->setFirstResult(AdminPagination::offset($page, self::PAGE_SIZE))
            ->setMaxResults(self::PAGE_SIZE);
        $this->applyPublishableScope($listQb);

        if (null !== $normalizedSubjectSlug) {
            $listQb->andWhere('sub.slug = :subjectSlug')
                ->setParameter('subjectSlug', $normalizedSubjectSlug);
        }
        $this->applyShowcaseFilters($listQb, $grade, $like);

        /** @var list<array<string, mixed>> $rawRows */
        $rawRows = $listQb->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getArrayResult();

        $rows = [];
        foreach ($rawRows as $raw) {
            $slug = \is_string($raw['slug']) ? $raw['slug'] : '';
            if ('' === $slug) {
                continue;
            }
            $gradeValue = $raw['gradeLevel'] instanceof GradeLevel
                ? $raw['gradeLevel']->value
                : (\is_int($raw['gradeLevel']) ? $raw['gradeLevel'] : (int) (\is_string($raw['gradeLevel']) ? $raw['gradeLevel'] : 0));

            $rows[] = new PublicQnaShowcaseCard(
                slug: $slug,
                publicTitle: \is_string($raw['publicTitle']) ? $raw['publicTitle'] : '',
                questionExcerpt: QnaText::excerpt(\is_string($raw['publicQuestionText']) ? $raw['publicQuestionText'] : '', 180),
                subjectName: \is_string($raw['subjectName']) ? $raw['subjectName'] : '',
                subjectSlug: \is_string($raw['subjectSlug']) ? $raw['subjectSlug'] : '',
                topicName: \is_string($raw['topicName']) ? $raw['topicName'] : '',
                gradeValue: $gradeValue,
                publishedAtLocal: $raw['publishedAt'] instanceof \DateTimeImmutable
                    ? QnaText::formatIstanbulDate($raw['publishedAt'])
                    : '',
            );
        }

        return new PublicQnaShowcasePage(
            total: $total,
            page: $page,
            lastPage: $lastPage,
            perPage: self::PAGE_SIZE,
            rows: $rows,
            subjectOptions: $this->loadPublishableSubjectOptions(),
        );
    }

    private function applyShowcaseFilters(QueryBuilder $qb, ?GradeLevel $grade, ?string $like): void
    {
        if ($grade instanceof GradeLevel) {
            $qb->andWhere('q.gradeLevel = :showcaseGrade')->setParameter('showcaseGrade', $grade);
        }
        if (null !== $like) {
            $qb->andWhere('p.publicTitle LIKE :showcaseQ OR p.publicQuestionText LIKE :showcaseQ')->setParameter('showcaseQ', $like);
        }
    }

    /**
     * Reads current publishable detail directly from database state.
     *
     * @phpstan-impure
     */
    public function findPublishedBySlug(string $slug): ?PublicQnaShowcaseDetail
    {
        $normalized = mb_strtolower(trim($slug), 'UTF-8');
        if ('' === $normalized) {
            return null;
        }

        $qb = $this->entityManager->createQueryBuilder()
            ->select(
                'p.slug AS slug',
                'p.publicTitle AS publicTitle',
                'p.publicQuestionText AS publicQuestionText',
                'p.publicAnswerText AS publicAnswerText',
                'p.publishedAt AS publishedAt',
                'q.gradeLevel AS gradeLevel',
                'sub.name AS subjectName',
                'sub.slug AS subjectSlug',
                'cs.name AS catalogSubjectName',
                'cu.name AS unitName',
                'ct.name AS topicName',
            )
            ->from(QnaPublicPublication::class, 'p')
            ->innerJoin('p.question', 'q')
            ->innerJoin('q.canonicalSubject', 'sub')
            ->innerJoin('q.catalogSubject', 'cs')
            ->innerJoin('q.catalogUnit', 'cu')
            ->innerJoin('q.catalogTopic', 'ct')
            ->andWhere('p.slug = :slug')
            ->setParameter('slug', $normalized)
            ->setMaxResults(1);
        $this->applyPublishableScope($qb);

        /** @var array<string, mixed>|null $raw */
        $raw = $qb->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        if (!\is_array($raw)) {
            return null;
        }

        $gradeValue = $raw['gradeLevel'] instanceof GradeLevel
            ? $raw['gradeLevel']->value
            : (\is_int($raw['gradeLevel']) ? $raw['gradeLevel'] : (int) (\is_string($raw['gradeLevel']) ? $raw['gradeLevel'] : 0));

        return new PublicQnaShowcaseDetail(
            slug: \is_string($raw['slug']) ? $raw['slug'] : $normalized,
            publicTitle: \is_string($raw['publicTitle']) ? $raw['publicTitle'] : '',
            publicQuestionText: \is_string($raw['publicQuestionText']) ? $raw['publicQuestionText'] : '',
            publicAnswerText: \is_string($raw['publicAnswerText']) ? $raw['publicAnswerText'] : '',
            subjectName: \is_string($raw['subjectName']) ? $raw['subjectName'] : '',
            subjectSlug: \is_string($raw['subjectSlug']) ? $raw['subjectSlug'] : '',
            catalogSubjectName: \is_string($raw['catalogSubjectName']) ? $raw['catalogSubjectName'] : '',
            unitName: \is_string($raw['unitName']) ? $raw['unitName'] : '',
            topicName: \is_string($raw['topicName']) ? $raw['topicName'] : '',
            gradeValue: $gradeValue,
            publishedAtLocal: $raw['publishedAt'] instanceof \DateTimeImmutable
                ? QnaText::formatIstanbulDate($raw['publishedAt'])
                : '',
        );
    }

    /**
     * @return list<PublicQnaSubjectFilterOption>
     */
    private function loadPublishableSubjectOptions(): array
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('DISTINCT sub.slug AS slug', 'sub.name AS name')
            ->from(QnaPublicPublication::class, 'p')
            ->innerJoin('p.question', 'q')
            ->innerJoin('q.canonicalSubject', 'sub')
            ->orderBy('sub.name', 'ASC')
            ->addOrderBy('sub.slug', 'ASC');
        $this->applyPublishableScope($qb);

        /** @var list<array{slug: mixed, name: mixed}> $rows */
        $rows = $qb->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getArrayResult();

        $options = [];
        foreach ($rows as $row) {
            $slug = \is_string($row['slug']) ? $row['slug'] : '';
            $label = \is_string($row['name']) ? $row['name'] : '';
            if ('' !== $slug && '' !== $label) {
                $options[] = new PublicQnaSubjectFilterOption($slug, $label);
            }
        }

        return $options;
    }

    private function applyPublishableScope(QueryBuilder $qb): void
    {
        $qb->andWhere('p.status = :pubStatus')
            ->andWhere('p.publishedAt IS NOT NULL')
            ->andWhere('q.visibility = :qVisibility')
            ->andWhere('q.status = :qStatus')
            ->andWhere('q.scope = :qScope')
            ->setParameter('pubStatus', QnaPublicPublicationStatus::Published)
            ->setParameter('qVisibility', QnaQuestionVisibility::Visible)
            ->setParameter('qStatus', QnaQuestionStatus::Answered)
            ->setParameter('qScope', QnaQuestionScope::Platform);
    }
}
