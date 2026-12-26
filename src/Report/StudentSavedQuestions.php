<?php

declare(strict_types=1);

namespace App\Report;

use App\Entity\StudentSavedQuestion;
use App\Entity\User;
use App\Exception\StudentPracticeException;
use App\Exception\StudentSavedQuestionException;
use App\Service\StudentAssessmentPractice;
use App\Service\StudentProfileManager;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Görev 91: saved questions for one student. Text is read from the same result
 * reader as the result page; nothing is copied into the saved row except the key and note.
 */
final class StudentSavedQuestions implements ResetInterface
{
    public const LIMIT = 300;

    /** @var array<string, array<string, mixed>|null> */
    private array $resultCache = [];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly StudentAssessmentPractice $practice,
        private readonly StudentProfileManager $profiles,
        private readonly ClockInterface $clock,
    ) {
    }

    public function reset(): void
    {
        $this->resultCache = [];
    }

    /**
     * @return array<string, true>
     */
    public function keysFor(User $student): array
    {
        $keys = [];
        foreach ($this->rows($student) as $row) {
            $keys[$row->getItemKey()] = true;
        }

        return $keys;
    }

    /**
     * @return array{items: list<array<string, mixed>>, subjects: list<string>}
     */
    public function listFor(User $student, ?string $subject): array
    {
        $grade = $this->grade($student);
        $items = [];
        $subjects = [];
        foreach ($this->rows($student) as $row) {
            $question = $this->visibleQuestion($student, $grade, $row->getItemKey());
            if (null === $question) {
                continue;
            }
            $subjects[$question['subject']] = true;
            if (null !== $subject && $subject !== $question['subject']) {
                continue;
            }
            $items[] = $question + [
                'key' => $row->getItemKey(),
                'note' => $row->getNote(),
            ];
        }
        $names = array_keys($subjects);
        sort($names);

        return ['items' => $items, 'subjects' => $names];
    }

    public function save(User $student, string $key): void
    {
        $grade = $this->grade($student);
        if (null === $this->visibleQuestion($student, $grade, $key)) {
            throw StudentSavedQuestionException::notFound();
        }
        $existing = $this->find($student, $key);
        if ($existing instanceof StudentSavedQuestion) {
            return;
        }
        if ($this->count($student) >= self::LIMIT) {
            throw StudentSavedQuestionException::limit();
        }
        $this->entityManager->persist(new StudentSavedQuestion($student, $key, $this->clock->now()));
        $this->entityManager->flush();
    }

    public function remove(User $student, string $key): void
    {
        $row = $this->ownedVisible($student, $key);
        $this->entityManager->remove($row);
        $this->entityManager->flush();
    }

    public function updateNote(User $student, string $key, string $note): void
    {
        $normalized = $this->normalizeNote($note);
        $row = $this->ownedVisible($student, $key);
        $row->changeNote($normalized);
        $this->entityManager->flush();
    }

    public function normalizeNote(string $note): ?string
    {
        $note = trim($note);
        if (mb_strlen($note) > StudentSavedQuestion::NOTE_MAX || str_contains($note, '<') || str_contains($note, '>')) {
            throw StudentSavedQuestionException::note();
        }

        return '' === $note ? null : $note;
    }

    private function ownedVisible(User $student, string $key): StudentSavedQuestion
    {
        $row = $this->find($student, $key);
        if (!$row instanceof StudentSavedQuestion) {
            throw StudentSavedQuestionException::notFound();
        }
        if (null === $this->visibleQuestion($student, $this->grade($student), $key)) {
            throw StudentSavedQuestionException::notFound();
        }

        return $row;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function visibleQuestion(User $student, \App\Enum\GradeLevel $grade, string $key): ?array
    {
        $parsed = $this->parseKey($key);
        if (null === $parsed) {
            return null;
        }
        $cacheKey = $student->getId()->toRfc4122().'|'.$grade->value.'|'.$parsed['code'];
        if (!\array_key_exists($cacheKey, $this->resultCache)) {
            try {
                $result = $this->practice->result($student, $grade, $parsed['code']);
                $this->resultCache[$cacheKey] = \is_array($result) ? $result : null;
            } catch (StudentPracticeException) {
                $this->resultCache[$cacheKey] = null;
            }
        }
        $view = $this->resultCache[$cacheKey];
        if (!\is_array($view) || !isset($view['questions']) || !\is_array($view['questions'])) {
            return null;
        }
        foreach ($view['questions'] as $question) {
            if (!\is_array($question) || (int) ($question['position'] ?? 0) !== $parsed['position']) {
                continue;
            }
            $subject = \is_string($view['subject'] ?? null) ? $view['subject'] : '';

            return $question + [
                'test_title' => (string) ($view['title'] ?? ''),
                'test_code' => $parsed['code'],
                'subject' => $subject,
            ];
        }

        return null;
    }

    /**
     * @return array{code: string, position: int}|null
     */
    private function parseKey(string $key): ?array
    {
        if (1 !== preg_match('/^([a-f0-9]{32}):([1-9][0-9]{0,2})$/', $key, $match)) {
            return null;
        }

        return ['code' => $match[1], 'position' => (int) $match[2]];
    }

    private function grade(User $student): \App\Enum\GradeLevel
    {
        $profile = $this->profiles->findForUser($student);
        if (null === $profile || !$profile->isOnboardingCompleted()) {
            throw StudentSavedQuestionException::notFound();
        }

        return $profile->getGradeLevel();
    }

    private function find(User $student, string $key): ?StudentSavedQuestion
    {
        $row = $this->entityManager->find(StudentSavedQuestion::class, [
            'user' => $student,
            'itemKey' => $key,
        ]);

        return $row instanceof StudentSavedQuestion ? $row : null;
    }

    /**
     * @return list<StudentSavedQuestion>
     */
    private function rows(User $student): array
    {
        /** @var list<StudentSavedQuestion> $rows */
        $rows = $this->entityManager->getRepository(StudentSavedQuestion::class)->findBy(
            ['user' => $student],
            ['savedAt' => 'DESC', 'itemKey' => 'ASC'],
        );

        return $rows;
    }

    private function count(User $student): int
    {
        return (int) $this->entityManager->getRepository(StudentSavedQuestion::class)->count(['user' => $student]);
    }
}
