<?php

declare(strict_types=1);

namespace App\Report;

use App\Entity\StudentMistakeMastery;
use App\Entity\StudentMistakeReview;
use App\Entity\User;
use App\Presentation\ResultPresentation;
use App\Service\StudentPracticeResultReader;
use App\Service\StudentTestHistoryQuery;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * "Yanlışlarım": the questions the student got wrong or left blank in their own finished
 * tests, with the correct answer and the explanation. Reads results through the same reader
 * as the result page, so it shows nothing the result page would not show.
 */
final class StudentMistakeNotebook
{
    public const ATTEMPT_LIMIT = 30;
    public const ITEM_LIMIT = 100;
    /** A new mistake first comes up for review this long after the test ends. */
    public const FIRST_REVIEW_AFTER = '+1 day';

    public function __construct(
        private readonly StudentTestHistoryQuery $history,
        private readonly StudentPracticeResultReader $results,
        private readonly ResultPresentation $presentation,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Each item carries `due` (its review time has come) and `next_review` (when it comes up).
     * With $dueOnly only due items are listed; the counts always cover the whole notebook.
     *
     * @return array{items: list<array<string, mixed>>, subjects: list<string>, wrong: int, blank: int, capped: bool, mastered: int, due: int}
     */
    public function forStudent(User $student, ?string $subject, bool $dueOnly = false): array
    {
        $mastered = $this->masteredKeys($student);
        $reviews = $this->reviews($student);
        $now = $this->clock->now();
        $due = 0;
        $masteredCount = 0;
        $items = [];
        $subjects = [];
        $wrong = 0;
        $blank = 0;
        $capped = false;
        foreach ($this->history->finishedAttempts($student, self::ATTEMPT_LIMIT) as $row) {
            $attempt = $row['attempt'];
            $view = $this->results->read($student, $attempt);
            if (null === $view) {
                continue;
            }
            $subjectName = $this->presentation->subjectName($attempt->getAssessment()->getSubject());
            foreach ($view['questions'] as $question) {
                // Açık uçlu sorular yeniden çözülemez (öğretmen puanlar); defterde yer almaz.
                if ('Doğru' === $question['label'] || $question['open_ended']) {
                    continue;
                }
                $key = $row['code'].':'.$question['position'];
                if (isset($mastered[$key])) {
                    ++$masteredCount;
                    continue;
                }
                $nextReview = isset($reviews[$key])
                    ? $reviews[$key]->getNextReviewAt()
                    : $this->finishedAt($attempt)->modify(self::FIRST_REVIEW_AFTER);
                $isDue = $nextReview <= $now;
                if ($isDue) {
                    ++$due;
                }
                $subjects[$subjectName] = true;
                if (null !== $subject && $subject !== $subjectName) {
                    continue;
                }
                if ($dueOnly && !$isDue) {
                    continue;
                }
                if (\count($items) >= self::ITEM_LIMIT) {
                    $capped = true;
                    continue;
                }
                'Boş' === $question['label'] ? ++$blank : ++$wrong;
                $items[] = $question + [
                    'test_title' => $view['title'],
                    'test_code' => $row['code'],
                    'subject' => $subjectName,
                    'key' => $key,
                    'due' => $isDue,
                    'next_review' => $nextReview,
                    'wrong_retries' => isset($reviews[$key]) ? $reviews[$key]->getWrongRetries() : 0,
                ];
            }
        }
        $names = array_keys($subjects);
        sort($names);

        return ['items' => $items, 'subjects' => $names, 'wrong' => $wrong, 'blank' => $blank, 'capped' => $capped, 'mastered' => $masteredCount, 'due' => $due];
    }

    /**
     * Checks a "tekrar çöz" answer against the student's own notebook item; a correct answer
     * moves the item out of the notebook.
     *
     * A wrong answer schedules the item again ({@see StudentMistakeReview::GAPS}).
     *
     * @return array{correct: bool, correct_answer: string, next_review: \DateTimeImmutable|null}|null null when the item is not in the notebook
     */
    public function answer(User $student, string $key, int $choice): ?array
    {
        foreach ($this->forStudent($student, null)['items'] as $item) {
            if ($item['key'] !== $key) {
                continue;
            }
            /** @var list<string> $options */
            $options = $item['options'];
            $picked = $options[$choice] ?? null;
            $correct = null !== $picked && $picked === $item['correct_answer'];
            $now = $this->clock->now();
            $itemKey = mb_substr($key, 0, 64);
            $review = $this->entityManager->find(StudentMistakeReview::class, ['user' => $student, 'itemKey' => $itemKey]);
            $nextReview = null;
            if ($correct) {
                $this->entityManager->persist(new StudentMistakeMastery($student, $itemKey, $now));
                if (null !== $review) {
                    $this->entityManager->remove($review);
                }
            } else {
                if (null === $review) {
                    $review = new StudentMistakeReview($student, $itemKey, $now);
                    $this->entityManager->persist($review);
                }
                $review->recordWrong($now);
                $nextReview = $review->getNextReviewAt();
            }
            $this->entityManager->flush();

            return ['correct' => $correct, 'correct_answer' => (string) $item['correct_answer'], 'next_review' => $nextReview];
        }

        return null;
    }

    /**
     * @return array<string, StudentMistakeReview>
     */
    private function reviews(User $student): array
    {
        $out = [];
        foreach ($this->entityManager->getRepository(StudentMistakeReview::class)->findBy(['user' => $student]) as $row) {
            $out[$row->getItemKey()] = $row;
        }

        return $out;
    }

    private function finishedAt(\App\Entity\AssessmentAttempt $attempt): \DateTimeImmutable
    {
        return $attempt->getSubmittedAt() ?? $attempt->getExpiredAt() ?? $attempt->getStartedAt();
    }

    /**
     * @return array<string, true>
     */
    private function masteredKeys(User $student): array
    {
        $keys = [];
        foreach ($this->entityManager->getRepository(StudentMistakeMastery::class)->findBy(['user' => $student]) as $row) {
            $keys[$row->getItemKey()] = true;
        }

        return $keys;
    }
}
