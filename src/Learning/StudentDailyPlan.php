<?php

declare(strict_types=1);

namespace App\Learning;

use App\Entity\User;
use App\Report\StudentMasteryQuery;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * X02 günlük plan: three small goals for today, ticked off from what the student actually did
 * today (Istanbul day). Nothing is stored; the plan is recomputed on each visit.
 */
final class StudentDailyPlan
{
    public const MISTAKE_GOAL = 3;
    private const ZONE = 'Europe/Istanbul';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly StudentMasteryQuery $mastery,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @return array{
     *     items: list<array{key: string, title: string, hint: string, done: bool, progress: ?string}>,
     *     done_count: int,
     *     weak_subject: ?string
     * }
     */
    public function forStudent(User $student): array
    {
        $zone = new \DateTimeZone(self::ZONE);
        $now = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($zone);
        $from = $now->setTime(0, 0)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $to = $now->setTime(0, 0)->modify('+1 day')->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $connection = $this->entityManager->getConnection();
        $id = $student->getId()->toBinary();

        $testsToday = (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM assessment_attempts WHERE user_id = ? AND cancelled_at IS NULL AND submitted_at >= ? AND submitted_at < ?',
            [$id, $from, $to],
        );
        $topicsToday = (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM student_topic_progress WHERE user_id = ? AND completed_at >= ? AND completed_at < ?',
            [$id, $from, $to],
        );
        $mistakesToday = (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM student_mistake_mastery WHERE user_id = ? AND mastered_at >= ? AND mastered_at < ?',
            [$id, $from, $to],
        );

        $weak = $this->mastery->forStudent($student->getId())['weak'];
        $weakSubject = [] === $weak ? null : (string) $weak[0]['subject'];

        $items = [
            [
                'key' => 'test',
                'title' => 'Bir test bitir',
                'hint' => null !== $weakSubject ? $weakSubject.' testlerinden başla; en zayıf kazanımın orada.' : 'Sınıfına açık testlerden birini seç.',
                'done' => $testsToday > 0,
                'progress' => null,
            ],
            [
                'key' => 'topic',
                'title' => 'Bir konuyu tamamla',
                'hint' => 'Konu anlatımını okuyup "Konuyu bitirdim" de.',
                'done' => $topicsToday > 0,
                'progress' => null,
            ],
            [
                'key' => 'mistakes',
                'title' => 'Yanlışlarından '.self::MISTAKE_GOAL.' tanesini tekrar çöz',
                'hint' => 'Doğru bildiğin soru Yanlışlarım\'dan çıkar.',
                'done' => $mistakesToday >= self::MISTAKE_GOAL,
                'progress' => min($mistakesToday, self::MISTAKE_GOAL).' / '.self::MISTAKE_GOAL,
            ],
        ];

        return [
            'items' => $items,
            'done_count' => \count(array_filter($items, static fn (array $i): bool => $i['done'])),
            'weak_subject' => $weakSubject,
        ];
    }
}
