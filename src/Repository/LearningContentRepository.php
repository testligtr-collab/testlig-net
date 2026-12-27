<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\LearningContent;
use App\Entity\Subject;
use App\Enum\GradeLevel;
use App\Enum\LearningContentScope;
use App\Enum\LearningContentStatus;
use App\Enum\LearningContentType;
use App\LearningContent\Document\VideoUrlParser;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<LearningContent>
 */
class LearningContentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, LearningContent::class);
    }

    public function findOneById(Uuid $id): ?LearningContent
    {
        return $this->find($id);
    }

    /**
     * Published platform contents for a canonical subject (placement bind choices).
     *
     * @return list<LearningContent>
     */
    public function findPublishedPlatformBySubject(Subject $subject): array
    {
        /** @var list<LearningContent> $rows */
        $rows = $this->createQueryBuilder('c')
            ->andWhere('IDENTITY(c.subject) = :subjectId')
            ->andWhere('c.scope = :scope')
            ->andWhere('c.status = :status')
            ->setParameter('subjectId', $subject->getId(), 'uuid')
            ->setParameter('scope', LearningContentScope::Platform)
            ->setParameter('status', LearningContentStatus::Published)
            ->orderBy('c.title', 'ASC')
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * Platform contents that share a stable code. More than one row is a conflict.
     *
     * @return list<LearningContent>
     */
    public function findPlatformByCode(string $code): array
    {
        /** @var list<LearningContent> $rows */
        $rows = $this->createQueryBuilder('content')
            ->andWhere('content.code = :code')
            ->andWhere('content.scope = :scope')
            ->setParameter('code', $code)
            ->setParameter('scope', LearningContentScope::Platform)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    public function save(LearningContent $entity, bool $flush = true): void
    {
        $this->getEntityManager()->persist($entity);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function countPlatformSimulationDraftsForAdmin(): int
    {
        return (int) $this->createQueryBuilder('content')
            ->select('COUNT(content.id)')
            ->andWhere('content.scope = :scope')
            ->andWhere('content.contentType = :type')
            ->andWhere('content.status = :status')
            ->setParameter('scope', LearningContentScope::Platform)
            ->setParameter('type', LearningContentType::Simulation)
            ->setParameter('status', LearningContentStatus::Draft)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Platform simulation drafts only (no institution scope).
     *
     * @return list<array{content_id: string, content_title: string, subject_name: string, updated_at: \DateTimeImmutable}>
     */
    public function listPlatformSimulationDraftsForAdmin(int $offset, int $limit): array
    {
        if ($offset < 0) {
            $offset = 0;
        }
        if ($limit < 1) {
            return [];
        }

        /** @var list<LearningContent> $contents */
        $contents = $this->createQueryBuilder('content')
            ->select('content', 'subject')
            ->innerJoin('content.subject', 'subject')
            ->andWhere('content.scope = :scope')
            ->andWhere('content.contentType = :type')
            ->andWhere('content.status = :status')
            ->setParameter('scope', LearningContentScope::Platform)
            ->setParameter('type', LearningContentType::Simulation)
            ->setParameter('status', LearningContentStatus::Draft)
            ->orderBy('content.updatedAt', 'DESC')
            ->addOrderBy('content.id', 'DESC')
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        $rows = [];
        foreach ($contents as $content) {
            $title = trim($content->getTitle());
            $subjectName = trim($content->getSubject()->getName());
            $rows[] = [
                'content_id' => $content->getId()->toRfc4122(),
                'content_title' => '' !== $title ? $title : 'Başlıksız içerik',
                'subject_name' => '' !== $subjectName ? $subjectName : 'Ders yok',
                'updated_at' => $content->getUpdatedAt(),
            ];
        }

        return $rows;
    }

    /**
     * @param array{q?: string, subject?: string, grade?: int, status?: string} $filters
     */
    public function countPlatformInteractiveForAdmin(LearningContentType $type, array $filters = []): int
    {
        $qb = $this->createQueryBuilder('content')
            ->select('COUNT(content.id)');
        $this->applyInteractiveAdminFilters($qb, $type, $filters);

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Status counts for the admin list header (archived excluded), ignoring the status filter.
     *
     * @param array{q?: string, subject?: string, grade?: int, status?: string} $filters
     *
     * @return array<string, int>
     */
    public function countPlatformInteractiveByStatusForAdmin(LearningContentType $type, array $filters = []): array
    {
        unset($filters['status']);
        $qb = $this->createQueryBuilder('content')
            ->select('content.status AS status', 'COUNT(content.id) AS total')
            ->groupBy('content.status');
        $this->applyInteractiveAdminFilters($qb, $type, $filters);
        $out = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $status = $row['status'] instanceof LearningContentStatus ? $row['status']->value : (string) $row['status'];
            $out[$status] = (int) $row['total'];
        }

        return $out;
    }

    /**
     * Subjects that have at least one non-archived platform item of this type.
     *
     * @return list<array{id: string, name: string}>
     */
    public function subjectsWithPlatformInteractive(LearningContentType $type): array
    {
        $rows = $this->createQueryBuilder('content')
            ->select('DISTINCT subject.id AS id', 'subject.name AS name')
            ->innerJoin('content.subject', 'subject')
            ->andWhere('content.scope = :scope')
            ->andWhere('content.contentType = :type')
            ->andWhere('content.status != :archived')
            ->setParameter('scope', LearningContentScope::Platform)
            ->setParameter('type', $type)
            ->setParameter('archived', LearningContentStatus::Archived)
            ->orderBy('subject.name', 'ASC')
            ->getQuery()
            ->getArrayResult();
        $out = [];
        foreach ($rows as $row) {
            $id = $row['id'];
            $out[] = ['id' => $id instanceof Uuid ? $id->toRfc4122() : (string) $id, 'name' => (string) $row['name']];
        }

        return $out;
    }

    /**
     * @param array{q?: string, subject?: string, grade?: int, status?: string} $filters
     */
    private function applyInteractiveAdminFilters(\Doctrine\ORM\QueryBuilder $qb, LearningContentType $type, array $filters): void
    {
        $qb->andWhere('content.scope = :scope')
            ->andWhere('content.contentType = :type')
            ->andWhere('content.status != :archived')
            ->setParameter('scope', LearningContentScope::Platform)
            ->setParameter('type', $type)
            ->setParameter('archived', LearningContentStatus::Archived);
        $q = trim((string) ($filters['q'] ?? ''));
        if ('' !== $q) {
            $qb->andWhere('LOWER(content.title) LIKE :q')
                ->setParameter('q', '%'.addcslashes(mb_strtolower($q, 'UTF-8'), '%_\\').'%');
        }
        $subject = (string) ($filters['subject'] ?? '');
        if ('' !== $subject && Uuid::isValid($subject)) {
            $qb->andWhere('IDENTITY(content.subject) = :subject')
                ->setParameter('subject', Uuid::fromString($subject), 'uuid');
        }
        $grade = GradeLevel::tryFrom((int) ($filters['grade'] ?? 0));
        if ($grade instanceof GradeLevel) {
            $qb->andWhere('content.gradeLevel = :grade')->setParameter('grade', $grade);
        }
        $status = LearningContentStatus::tryFrom((string) ($filters['status'] ?? ''));
        if ($status instanceof LearningContentStatus && LearningContentStatus::Archived !== $status) {
            $qb->andWhere('content.status = :status')->setParameter('status', $status);
        }
    }

    /**
     * @param array{q?: string, subject?: string, grade?: int, status?: string} $filters
     *
     * @return list<LearningContent>
     */
    public function listPlatformInteractiveForAdmin(LearningContentType $type, int $offset, int $limit, array $filters = []): array
    {
        if ($offset < 0) {
            $offset = 0;
        }
        if ($limit < 1) {
            return [];
        }

        $qb = $this->createQueryBuilder('content')
            ->select('content', 'subject', 'revision')
            ->innerJoin('content.subject', 'subject')
            ->leftJoin('content.currentRevision', 'revision');
        $this->applyInteractiveAdminFilters($qb, $type, $filters);
        /** @var list<LearningContent> $contents */
        $contents = $qb
            ->orderBy('content.updatedAt', 'DESC')
            ->addOrderBy('content.id', 'DESC')
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $contents;
    }

    public function countPlatformLinkedVideosForAdmin(): int
    {
        return \count($this->platformLinkedVideoInventoryRows());
    }

    /**
     * Platform LearningContent current-revision video blocks only (YouTube/Vimeo).
     *
     * @return list<array{content_id: string, content_title: string, provider: string}>
     */
    public function listPlatformLinkedVideosForAdmin(int $offset, int $limit): array
    {
        $rows = $this->platformLinkedVideoInventoryRows();
        if ($offset < 0) {
            $offset = 0;
        }
        if ($limit < 1) {
            return [];
        }

        return \array_slice($rows, $offset, $limit);
    }

    /**
     * One query: platform contents with current revision; video blocks validated in memory.
     * Top-level video only (schema forbids nested video). Callout children are not scanned for video.
     *
     * @return list<array{content_id: string, content_title: string, provider: string}>
     */
    private function platformLinkedVideoInventoryRows(): array
    {
        /** @var list<LearningContent> $contents */
        $contents = $this->createQueryBuilder('content')
            ->select('content', 'revision')
            ->innerJoin('content.currentRevision', 'revision')
            ->andWhere('content.scope = :scope')
            ->setParameter('scope', LearningContentScope::Platform)
            ->orderBy('content.updatedAt', 'DESC')
            ->addOrderBy('content.id', 'DESC')
            ->getQuery()
            ->getResult();

        $rows = [];
        foreach ($contents as $content) {
            $revision = $content->getCurrentRevision();
            if (null === $revision) {
                continue;
            }
            $blocks = $revision->getStructuredContent()['blocks'] ?? [];
            if (!\is_array($blocks)) {
                continue;
            }
            foreach ($blocks as $block) {
                if (!\is_array($block) || 'video' !== ($block['type'] ?? null)) {
                    continue;
                }
                $provider = $block['provider'] ?? null;
                $id = $block['providerVideoId'] ?? null;
                if (!\is_string($provider) || !\is_string($id) || !VideoUrlParser::isProviderId($provider, $id)) {
                    continue;
                }
                $title = trim($content->getTitle());
                $rows[] = [
                    'content_id' => $content->getId()->toRfc4122(),
                    'content_title' => '' !== $title ? $title : 'Başlıksız içerik',
                    'provider' => $provider,
                ];
            }
        }

        return $rows;
    }
}
