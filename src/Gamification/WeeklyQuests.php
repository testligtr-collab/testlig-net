<?php

declare(strict_types=1);

namespace App\Gamification;

use App\Entity\StudentQuestCompletion;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * X03 haftalık görevler: three quests a week (Monday–Sunday, Istanbul), picked in turn from a small
 * pool so they change every week. Progress is read from this week's activity; a finished quest is
 * stored once and adds BONUS_POINTS to the student's points.
 */
final class WeeklyQuests
{
    public const BONUS_POINTS = 30;
    private const ZONE = 'Europe/Istanbul';

    /**
     * @return list<array{key: string, title: string, goal: int}>
     */
    public static function pool(): array
    {
        return [
            ['key' => 'tests', 'title' => 'Bu hafta 5 test bitir', 'goal' => 5],
            ['key' => 'topics', 'title' => 'Bu hafta 3 konu tamamla', 'goal' => 3],
            ['key' => 'mistakes', 'title' => 'Bu hafta Yanlışlarım\'dan 10 soru öğren', 'goal' => 10],
            ['key' => 'days', 'title' => 'Bu hafta 4 farklı gün çalış', 'goal' => 4],
        ];
    }

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @return array{
     *     week: string, ends: \DateTimeImmutable,
     *     quests: list<array{key: string, title: string, goal: int, progress: int, done: bool, new: bool}>
     * }
     */
    public function thisWeek(User $student): array
    {
        $zone = new \DateTimeZone(self::ZONE);
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $local = $now->setTimezone($zone);
        $monday = $local->setTime(0, 0)->modify('-'.((int) $local->format('N') - 1).' days');
        $nextMonday = $monday->modify('+7 days');
        $week = $local->format('o').'-W'.$local->format('W');
        $from = $monday->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $to = $nextMonday->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');

        $connection = $this->entityManager->getConnection();
        $id = $student->getId()->toBinary();
        $moments = [];
        $counts = ['tests' => 0, 'topics' => 0, 'mistakes' => 0];
        foreach ([
            'tests' => 'SELECT submitted_at FROM assessment_attempts WHERE user_id = ? AND cancelled_at IS NULL AND submitted_at >= ? AND submitted_at < ?',
            'topics' => 'SELECT completed_at FROM student_topic_progress WHERE user_id = ? AND completed_at >= ? AND completed_at < ?',
            'mistakes' => 'SELECT mastered_at FROM student_mistake_mastery WHERE user_id = ? AND mastered_at >= ? AND mastered_at < ?',
        ] as $key => $sql) {
            foreach ($connection->fetchFirstColumn($sql, [$id, $from, $to]) as $value) {
                if (\is_string($value) && '' !== $value) {
                    ++$counts[$key];
                    $moments[] = (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))->setTimezone($zone)->format('Y-m-d');
                }
            }
        }
        $counts['days'] = \count(array_unique($moments));

        $stored = [];
        foreach ($this->entityManager->getRepository(StudentQuestCompletion::class)->findBy(['user' => $student, 'week' => $week]) as $row) {
            $stored[$row->getQuestKey()] = true;
        }

        $pool = self::pool();
        $skip = ((int) $local->format('W')) % \count($pool);
        $quests = [];
        $changed = false;
        foreach ($pool as $index => $quest) {
            if ($index === $skip) {
                continue;
            }
            $progress = min($counts[$quest['key']] ?? 0, $quest['goal']);
            $done = isset($stored[$quest['key']]);
            $new = false;
            if (!$done && $progress >= $quest['goal']) {
                $this->entityManager->persist(new StudentQuestCompletion($student, $week, $quest['key'], $now));
                $done = true;
                $new = true;
                $changed = true;
            }
            $quests[] = $quest + ['progress' => $progress, 'done' => $done, 'new' => $new];
        }
        if ($changed) {
            $this->entityManager->flush();
        }

        return ['week' => $week, 'ends' => $nextMonday->modify('-1 second'), 'quests' => $quests];
    }

    public function completedCount(User $student): int
    {
        return $this->entityManager->getRepository(StudentQuestCompletion::class)->count(['user' => $student]);
    }
}
