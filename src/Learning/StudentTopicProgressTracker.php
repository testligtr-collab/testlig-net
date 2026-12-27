<?php

declare(strict_types=1);

namespace App\Learning;

use App\Dto\StudentTopicDetail;
use App\Entity\StudentTopicProgress;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * M08 ders ilerlemesi: records the topic a student opens and lets them mark it finished.
 */
final class StudentTopicProgressTracker
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Upsert in one statement, so two tabs opening the same topic never collide.
     */
    public function seen(User $student, StudentTopicDetail $detail): void
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $this->entityManager->getConnection()->executeStatement(
            'INSERT INTO student_topic_progress (user_id, topic_id, subject_slug, unit_slug, topic_slug, subject_name, topic_name, first_seen_at, last_seen_at, completed_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NULL)
             ON DUPLICATE KEY UPDATE subject_slug = VALUES(subject_slug), unit_slug = VALUES(unit_slug), topic_slug = VALUES(topic_slug),
                 subject_name = VALUES(subject_name), topic_name = VALUES(topic_name), last_seen_at = VALUES(last_seen_at)',
            [
                $student->getId()->toBinary(),
                mb_substr($detail->topic->id, 0, 36),
                mb_substr($detail->subject->slug, 0, 120),
                mb_substr($detail->unit->slug, 0, 160),
                mb_substr($detail->topic->slug, 0, 160),
                mb_substr($detail->subject->name, 0, 120),
                mb_substr($detail->topic->name, 0, 200),
                $now,
                $now,
            ],
        );
    }

    public function setCompleted(User $student, StudentTopicDetail $detail, bool $completed): void
    {
        $this->seen($student, $detail);
        $now = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $connection = $this->entityManager->getConnection();
        if ($completed) {
            $connection->executeStatement('UPDATE student_topic_progress SET completed_at = COALESCE(completed_at, ?) WHERE user_id = ? AND topic_id = ?', [$now, $student->getId()->toBinary(), $detail->topic->id]);
        } else {
            $connection->executeStatement('UPDATE student_topic_progress SET completed_at = NULL WHERE user_id = ? AND topic_id = ?', [$student->getId()->toBinary(), $detail->topic->id]);
        }
    }

    public function latest(User $student): ?StudentTopicProgress
    {
        /** @var StudentTopicProgress|null $row */
        $row = $this->entityManager->createQueryBuilder()
            ->select('p')
            ->from(StudentTopicProgress::class, 'p')
            ->andWhere('p.user = :u')->setParameter('u', $student->getId(), 'uuid')
            ->orderBy('p.lastSeenAt', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $row;
    }

    /**
     * @param list<string> $topicIds
     *
     * @return array<string, bool> topic id => completed
     */
    public function states(User $student, array $topicIds): array
    {
        if ([] === $topicIds) {
            return [];
        }
        /** @var list<StudentTopicProgress> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('p')
            ->from(StudentTopicProgress::class, 'p')
            ->andWhere('p.user = :u')->setParameter('u', $student->getId(), 'uuid')
            ->andWhere('p.topicId IN (:ids)')->setParameter('ids', $topicIds)
            ->getQuery()
            ->getResult();
        $out = [];
        foreach ($rows as $row) {
            $out[$row->getTopicId()] = null !== $row->getCompletedAt();
        }

        return $out;
    }

    /**
     * Topic ids this student has marked completed.
     *
     * @return array<string, true>
     */
    public function completedTopicIds(User $student): array
    {
        /** @var list<array{topicId: string}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('p.topicId')
            ->from(StudentTopicProgress::class, 'p')
            ->andWhere('p.user = :u')->setParameter('u', $student->getId(), 'uuid')
            ->andWhere('p.completedAt IS NOT NULL')
            ->getQuery()
            ->getArrayResult();
        $out = [];
        foreach ($rows as $row) {
            $out[$row['topicId']] = true;
        }

        return $out;
    }
}
