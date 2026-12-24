<?php

declare(strict_types=1);

namespace App\Report;

use App\Entity\User;
use App\Presentation\ResultPresentation;
use App\Service\StudentPracticeResultReader;
use App\Service\StudentTestHistoryQuery;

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
    ) {
    }

    /**
     * @return array{items: list<array<string, mixed>>, subjects: list<string>, wrong: int, blank: int, capped: bool}
     */
    public function forStudent(User $student, ?string $subject): array
    {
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
                ];
            }
        }
        $names = array_keys($subjects);
        sort($names);

        return ['items' => $items, 'subjects' => $names, 'wrong' => $wrong, 'blank' => $blank, 'capped' => $capped];
    }
}
