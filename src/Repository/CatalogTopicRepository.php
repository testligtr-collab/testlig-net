<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\CatalogTopic;
use App\Entity\CatalogUnit;
use App\Entity\Subject;
use App\Enum\CatalogPublicationStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<CatalogTopic>
 */
final class CatalogTopicRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CatalogTopic::class);
    }

    public function findOneById(Uuid $id): ?CatalogTopic
    {
        return $this->find($id);
    }

    public function findOneByUnitAndSlug(CatalogUnit $unit, string $slug): ?CatalogTopic
    {
        /** @var CatalogTopic|null $topic */
        $topic = $this->createQueryBuilder('t')
            ->andWhere('t.unit = :unit')
            ->andWhere('t.slug = :slug')
            ->setParameter('unit', $unit->getId(), 'uuid')
            ->setParameter('slug', $slug)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $topic;
    }

    public function findOneBySourceIdentity(?string $version, ?string $code, int $occurrence): ?CatalogTopic
    {
        if (null === $version || null === $code) {
            return null;
        }

        return $this->findOneBy([
            'sourceVersion' => $version,
            'sourceCode' => $code,
            'sourceOccurrence' => $occurrence,
        ]);
    }

    /**
     * @return list<CatalogTopic>
     */
    public function findByUnitOrdered(CatalogUnit $unit): array
    {
        /** @var list<CatalogTopic> $rows */
        $rows = $this->createQueryBuilder('t')
            ->andWhere('t.unit = :unit')
            ->setParameter('unit', $unit->getId(), 'uuid')
            ->orderBy('t.position', 'ASC')
            ->addOrderBy('t.name', 'ASC')
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * All topics grouped by unit id (RFC 4122), each group ordered like findByUnitOrdered().
     *
     * @return array<string, list<CatalogTopic>>
     */
    public function findAllGroupedByUnit(): array
    {
        /** @var list<CatalogTopic> $rows */
        $rows = $this->createQueryBuilder('t')
            ->orderBy('t.position', 'ASC')
            ->addOrderBy('t.name', 'ASC')
            ->getQuery()
            ->getResult();
        $grouped = [];
        foreach ($rows as $topic) {
            $grouped[$topic->getUnit()->getId()->toRfc4122()][] = $topic;
        }

        return $grouped;
    }

    /**
     * @return list<CatalogTopic>
     */
    public function findPublishedByUnit(CatalogUnit $unit): array
    {
        /** @var list<CatalogTopic> $rows */
        $rows = $this->createQueryBuilder('t')
            ->andWhere('t.unit = :unit')
            ->andWhere('t.status = :status')
            ->setParameter('unit', $unit->getId(), 'uuid')
            ->setParameter('status', CatalogPublicationStatus::Published)
            ->orderBy('t.position', 'ASC')
            ->addOrderBy('t.name', 'ASC')
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * Non-archived catalog topics whose subject maps to the given canonical Subject.
     *
     * @return list<CatalogTopic>
     */
    public function findBindableForCanonicalSubject(Subject $canonical): array
    {
        /** @var list<CatalogTopic> $rows */
        $rows = $this->createQueryBuilder('t')
            ->addSelect('u', 's')
            ->innerJoin('t.unit', 'u')
            ->innerJoin('u.subject', 's')
            ->andWhere('IDENTITY(s.canonicalSubject) = :canonicalId')
            ->andWhere('t.status != :archived')
            ->andWhere('u.status != :archived')
            ->andWhere('s.status != :archived')
            ->setParameter('canonicalId', $canonical->getId(), 'uuid')
            ->setParameter('archived', CatalogPublicationStatus::Archived)
            ->orderBy('s.name', 'ASC')
            ->addOrderBy('u.position', 'ASC')
            ->addOrderBy('t.position', 'ASC')
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * Published topics whose unit and subject are also published.
     *
     * @return list<CatalogTopic>
     */
    public function findBindablePublished(): array
    {
        /** @var list<CatalogTopic> $rows */
        $rows = $this->createQueryBuilder('t')
            ->addSelect('u', 's')
            ->innerJoin('t.unit', 'u')
            ->innerJoin('u.subject', 's')
            ->andWhere('t.status = :published')
            ->andWhere('u.status = :published')
            ->andWhere('s.status = :published')
            ->setParameter('published', CatalogPublicationStatus::Published)
            ->orderBy('s.gradeLevel', 'ASC')
            ->addOrderBy('s.position', 'ASC')
            ->addOrderBy('u.position', 'ASC')
            ->addOrderBy('t.position', 'ASC')
            ->getQuery()
            ->getResult();

        return $rows;
    }

    public function existsSlugForUnit(CatalogUnit $unit, string $slug, ?Uuid $exceptId = null): bool
    {
        $qb = $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->andWhere('t.unit = :unit')
            ->andWhere('t.slug = :slug')
            ->setParameter('unit', $unit->getId(), 'uuid')
            ->setParameter('slug', $slug);
        if ($exceptId instanceof Uuid) {
            $qb->andWhere('t.id != :except')->setParameter('except', $exceptId, 'uuid');
        }

        return (int) $qb->getQuery()->getSingleScalarResult() > 0;
    }

    public function countByUnit(CatalogUnit $unit): int
    {
        return (int) $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->andWhere('t.unit = :unit')
            ->setParameter('unit', $unit->getId(), 'uuid')
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function save(CatalogTopic $topic, bool $flush = true): void
    {
        $this->getEntityManager()->persist($topic);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Published topics of a grade whose unit and subject are also published (ids only).
     *
     * @return list<array{subject: string, unit: string, topic: string}>
     */
    public function findPublishedIdsByGrade(\App\Enum\GradeLevel $grade): array
    {
        /** @var list<array{t_id: mixed, u_id: mixed, s_id: mixed}> $rows */
        $rows = $this->createQueryBuilder('t')
            ->select('t.id AS t_id', 'u.id AS u_id', 's.id AS s_id')
            ->innerJoin('t.unit', 'u')
            ->innerJoin('u.subject', 's')
            ->andWhere('s.gradeLevel = :grade')
            ->andWhere('s.status = :status')
            ->andWhere('u.status = :status')
            ->andWhere('t.status = :status')
            ->setParameter('grade', $grade)
            ->setParameter('status', CatalogPublicationStatus::Published)
            ->getQuery()
            ->getArrayResult();

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'subject' => self::idString($row['s_id']),
                'unit' => self::idString($row['u_id']),
                'topic' => self::idString($row['t_id']),
            ];
        }

        return $out;
    }

    private static function idString(mixed $id): string
    {
        if ($id instanceof Uuid) {
            return $id->toRfc4122();
        }
        if (\is_string($id) && 16 === \strlen($id)) {
            return Uuid::fromBinary($id)->toRfc4122();
        }

        return \is_scalar($id) ? (string) $id : '';
    }
}
