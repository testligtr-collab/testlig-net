<?php

declare(strict_types=1);

namespace App\Gamification;

use App\Entity\StudentBadge;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * X03 oyunlaştırma (Hüseyin, 25.12.2026): points, level, day streak and badges for one student.
 *
 * Everything is derived from what the student already did (submitted tests, correct answers in
 * the mastery snapshots, completed topics, mastered mistakes); nothing is awarded by hand and no
 * other student is shown (no leaderboard). Earned badges are stored once so they stay earned.
 */
final class StudentAchievements
{
    public const POINTS_PER_TEST = 10;
    public const POINTS_PER_CORRECT = 2;
    public const POINTS_PER_TOPIC = 5;
    public const POINTS_PER_MISTAKE = 3;
    /** Streak days are read from this many most recent moments per source. */
    private const ACTIVITY_LIMIT = 500;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
        private readonly WeeklyQuests $weeklyQuests,
        private readonly \App\Service\Notification\StudentNotificationFanout $notificationFanout,
        private readonly \Psr\Log\LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{
     *     points: int, level: int, level_floor: int, next_level_at: int,
     *     counters: array{tests: int, correct: int, topics: int, mistakes: int, streak: int},
     *     streak: array{current: int, best: int, active_today: bool},
     *     badges: list<array{key: string, title: string, description: string, goal: int, progress: int, earned: bool, awarded_at: ?\DateTimeImmutable, new: bool}>,
     *     earned_count: int,
     *     quests: array{week: string, ends: \DateTimeImmutable, quests: list<array{key: string, title: string, goal: int, progress: int, done: bool, new: bool}>},
     *     quest_bonus: int
     * }
     */
    public function forStudent(User $student): array
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $connection = $this->entityManager->getConnection();
        $id = $student->getId()->toBinary();

        $tests = (int) $connection->fetchOne('SELECT COUNT(*) FROM assessment_attempts WHERE user_id = ? AND submitted_at IS NOT NULL AND cancelled_at IS NULL', [$id]);
        $correct = (int) $connection->fetchOne('SELECT COALESCE(SUM(correct_count), 0) FROM outcome_mastery_snapshots WHERE user_id = ?', [$id]);
        $topics = (int) $connection->fetchOne('SELECT COUNT(*) FROM student_topic_progress WHERE user_id = ? AND completed_at IS NOT NULL', [$id]);
        $mistakes = (int) $connection->fetchOne('SELECT COUNT(*) FROM student_mistake_mastery WHERE user_id = ?', [$id]);

        $moments = [];
        $limit = self::ACTIVITY_LIMIT;
        foreach ([
            "SELECT submitted_at FROM assessment_attempts WHERE user_id = ? AND submitted_at IS NOT NULL AND cancelled_at IS NULL ORDER BY submitted_at DESC LIMIT {$limit}",
            "SELECT completed_at FROM student_topic_progress WHERE user_id = ? AND completed_at IS NOT NULL ORDER BY completed_at DESC LIMIT {$limit}",
            "SELECT mastered_at FROM student_mistake_mastery WHERE user_id = ? ORDER BY mastered_at DESC LIMIT {$limit}",
        ] as $sql) {
            foreach ($connection->fetchFirstColumn($sql, [$id]) as $value) {
                if (\is_string($value) && '' !== $value) {
                    $moments[] = new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
                }
            }
        }
        $streak = StreakCalculator::compute($moments, $now);

        $counters = ['tests' => $tests, 'correct' => $correct, 'topics' => $topics, 'mistakes' => $mistakes, 'streak' => $streak['best']];
        $quests = $this->weeklyQuests->thisWeek($student);
        $questBonus = $this->weeklyQuests->completedCount($student) * WeeklyQuests::BONUS_POINTS;
        $points = $questBonus + $tests * self::POINTS_PER_TEST + $correct * self::POINTS_PER_CORRECT + $topics * self::POINTS_PER_TOPIC + $mistakes * self::POINTS_PER_MISTAKE;
        $level = self::levelFor($points);

        $stored = [];
        foreach ($this->entityManager->getRepository(StudentBadge::class)->findBy(['user' => $student]) as $badge) {
            $stored[$badge->getBadgeKey()] = $badge;
        }
        $badges = [];
        $newlyEarned = [];
        $earnedCount = 0;
        foreach (BadgeCatalog::all() as $definition) {
            $progress = $counters[$definition['counter']] ?? 0;
            $awarded = $stored[$definition['key']] ?? null;
            $new = false;
            if (null === $awarded && $progress >= $definition['goal']) {
                $awarded = new StudentBadge($student, $definition['key'], $now);
                $this->entityManager->persist($awarded);
                $newlyEarned[$definition['key']] = $definition['title'];
                $new = true;
            }
            if (null !== $awarded) {
                ++$earnedCount;
            }
            $badges[] = [
                'key' => $definition['key'],
                'title' => $definition['title'],
                'description' => $definition['description'],
                'goal' => $definition['goal'],
                'progress' => min($progress, $definition['goal']),
                'earned' => null !== $awarded,
                'awarded_at' => $awarded?->getAwardedAt(),
                'new' => $new,
            ];
        }
        if ([] !== $newlyEarned) {
            $this->entityManager->flush();
            foreach ($newlyEarned as $key => $title) {
                try {
                    $this->notificationFanout->afterBadge($student, $key, $title);
                } catch (\Throwable $exception) {
                    $this->logger->error('Badge notification failed.', ['badge' => $key, 'exception' => $exception]);
                }
            }
        }

        return [
            'points' => $points,
            'quests' => $quests,
            'quest_bonus' => $questBonus,
            'level' => $level,
            'level_floor' => self::pointsForLevel($level),
            'next_level_at' => self::pointsForLevel($level + 1),
            'counters' => $counters,
            'streak' => $streak,
            'badges' => $badges,
            'earned_count' => $earnedCount,
        ];
    }

    /**
     * Level n starts at 25·n·(n−1) points: 0, 50, 150, 300, 500, 750, ….
     */
    public static function pointsForLevel(int $level): int
    {
        $level = max(1, $level);

        return 25 * $level * ($level - 1);
    }

    public static function levelFor(int $points): int
    {
        $level = 1;
        while (self::pointsForLevel($level + 1) <= $points) {
            ++$level;
        }

        return $level;
    }
}
