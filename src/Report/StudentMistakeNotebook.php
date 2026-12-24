<?php

declare(strict_types=1);

namespace App\Report;

use App\Entity\StudentMistakeMastery;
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

    public function __construct(
        private readonly StudentTestHistoryQuery $history,
        private readonly StudentPracticeResultReader $results,
        private readonly ResultPresentation $presentation,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @return array{items: list<array<string, mixed>>, subjects: list<string>, wrong: int, blank: int, capped: bool, mastered: int}
     */
    public function forStudent(User $student, ?string $subject): array
    {
        $mastered = $this->masteredKeys($student);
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
                if ('Doğru' === $question['label']) {
                    continue;
                }
                $key = $row['code'].':'.$question['position'];
                if (isset($mastered[$key])) {
                    ++$masteredCount;
                    continue;
                }
                $subjects[$subjectName] = true;
                if (null !== $subject && $subject !== $subjectName) {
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
                ];
            }
        }
        $names = array_keys($subjects);
        sort($names);

        return ['items' => $items, 'subjects' => $names, 'wrong' => $wrong, 'blank' => $blank, 'capped' => $capped, 'mastered' => $masteredCount];
    }

    /**
     * Checks a "tekrar çöz" answer against the student's own notebook item; a correct answer
     * moves the item out of the notebook.
     *
     * @return array{correct: bool, correct_answer: string}|null null when the item is not in the notebook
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
            if ($correct) {
                $this->entityManager->persist(new StudentMistakeMastery($student, mb_substr($key, 0, 64), $this->clock->now()));
                $this->entityManager->flush();
            }

            return ['correct' => $correct, 'correct_answer' => (string) $item['correct_answer']];
        }

        return null;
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
