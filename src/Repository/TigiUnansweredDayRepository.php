<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\TigiUnansweredDay;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TigiUnansweredDay>
 */
class TigiUnansweredDayRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TigiUnansweredDay::class);
    }

    public function incrementToday(\DateTimeImmutable $now): void
    {
        $day = $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
        $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO tigi_unanswered_days (day, unanswered_count) VALUES (?, 1) ON DUPLICATE KEY UPDATE unanswered_count = unanswered_count + 1',
            [$day],
        );
    }

    public function sumLastDays(int $days, \DateTimeImmutable $now): int
    {
        $from = $now->setTimezone(new \DateTimeZone('UTC'))->setTime(0, 0)->modify(\sprintf('-%d days', max(0, $days - 1)));

        return (int) $this->createQueryBuilder('row')
            ->select('COALESCE(SUM(row.unansweredCount), 0)')
            ->andWhere('row.day >= :from')
            ->setParameter('from', $from)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
