<?php

declare(strict_types=1);

namespace App\Service;

use App\Attempt\Answer\AttemptAnswerReader;
use App\Entity\AssessmentAttempt;
use App\Entity\AssessmentAttemptAnswer;
use App\Entity\AssessmentAttemptItem;
use App\Entity\AssessmentItemScore;
use App\Entity\AssessmentScoringRun;
use App\Entity\QuestionAnswerKey;
use App\Entity\QuestionRevision;
use App\Entity\User;
use App\Enum\ItemScoreOutcome;
use App\Enum\QuestionType;
use App\Enum\ScoringRunStatus;
use App\Exception\QuestionException;
use App\Presentation\ResultPresentation;
use App\Question\Answer\QuestionAnswerIntegrityHasher;
use App\Question\Content\QuestionContentView;
use App\Question\Content\QuestionPlainText;
use App\Repository\AssessmentAttemptAnswerRepository;
use App\Repository\AssessmentAttemptItemRepository;
use App\Repository\AssessmentItemScoreRepository;
use App\Repository\AssessmentScoringRunRepository;
use App\Repository\QuestionAnswerKeyRepository;
use App\Repository\QuestionRevisionOptionRepository;

/**
 * Owner-only result text for a terminal practice attempt.
 *
 * Answer keys are read on the server after submit and are not copied into the view.
 */
final class StudentPracticeResultReader
{
    public function __construct(
        private readonly AssessmentScoringRunRepository $runs,
        private readonly AssessmentItemScoreRepository $scores,
        private readonly AssessmentAttemptItemRepository $items,
        private readonly AssessmentAttemptAnswerRepository $answers,
        private readonly QuestionAnswerKeyRepository $answerKeys,
        private readonly QuestionRevisionOptionRepository $options,
        private readonly \App\Assessment\Release\ResultVisibility $visibility,
        private readonly QuestionAnswerIntegrityHasher $hasher,
        private readonly AttemptAnswerReader $answerReader,
        private readonly ResultPresentation $presentation,
    ) {
    }

    /**
     * @return array{
     *     title: string,
     *     correct: int,
     *     incorrect: int,
     *     unanswered: int,
     *     earned: string,
     *     total: string,
     *     percentage: string,
     *     questions: list<array{
     *         position: int,
     *         stem: list<string>,
     *         stem_blocks: list<array<string, mixed>>,
     *         options: list<string>,
     *         student_answer: string,
     *         correct_answer: string,
     *         label: string,
     *         explanation: list<string>,
     *         explanation_blocks: list<array<string, mixed>>,
     *         points: string,
     *         open_ended: bool,
     *         awarded: string
     *     }>
     * }|null
     */
    public function read(User $student, AssessmentAttempt $attempt): ?array
    {
        if (!$attempt->getUser()->getId()->equals($student->getId())) {
            return null;
        }
        if ($this->visibility->isWithheld($attempt)) {
            return null;
        }

        return $this->readScored($attempt);
    }

    /**
     * Elle yayın: the result exists but the school has not released it yet.
     */
    public function isWithheld(AssessmentAttempt $attempt): bool
    {
        return $this->visibility->isWithheld($attempt);
    }

    /**
     * The attempt waits for the teacher to grade its open-ended answers.
     */
    public function isPendingManual(AssessmentAttempt $attempt): bool
    {
        $run = $this->runs->findLatestForAttempt($attempt->getId());

        return $run instanceof AssessmentScoringRun && ScoringRunStatus::PendingManual === $run->getStatus();
    }

    /**
     * Scored result text. Does not authorize the caller.
     *
     * Decrypts with the attempt owner. Callers must already have proven access.
     *
     * @return array{
     *     title: string,
     *     correct: int,
     *     incorrect: int,
     *     unanswered: int,
     *     earned: string,
     *     total: string,
     *     percentage: string,
     *     questions: list<array{
     *         position: int,
     *         stem: list<string>,
     *         stem_blocks: list<array<string, mixed>>,
     *         options: list<string>,
     *         student_answer: string,
     *         correct_answer: string,
     *         label: string,
     *         explanation: list<string>,
     *         explanation_blocks: list<array<string, mixed>>,
     *         points: string,
     *         open_ended: bool,
     *         awarded: string
     *     }>
     * }|null
     */
    public function readScored(AssessmentAttempt $attempt, bool $imageNote = false): ?array
    {
        $run = $this->runs->findLatestForAttempt($attempt->getId());
        if (!$run instanceof AssessmentScoringRun || ScoringRunStatus::Completed !== $run->getStatus()) {
            return null;
        }
        if (!$run->getAttempt()->getId()->equals($attempt->getId())) {
            return null;
        }

        $scores = [];
        foreach ($this->scores->findAllForRun($run->getId()) as $score) {
            if (!$score->getAttempt()->getId()->equals($attempt->getId())) {
                return null;
            }
            $scores[$score->getAttemptItem()->getId()->toRfc4122()] = $score;
        }

        $questions = [];
        $revision = $attempt->getAssessmentRevision();
        foreach ($this->items->findItemsForAttemptOrdered($attempt->getId()) as $item) {
            $score = $scores[$item->getId()->toRfc4122()] ?? null;
            if (!$score instanceof AssessmentItemScore) {
                return null;
            }
            $questionRevision = $item->getQuestionRevision();
            // Sınıf testlerinde yazılı cevaplı soru yalnız açık uçlu (öğretmen puanlar) olarak yazılabilir.
            $openEnded = QuestionType::ShortAnswer === $questionRevision->getType();
            if (!$openEnded && QuestionType::SingleChoice !== $questionRevision->getType()) {
                return null;
            }
            if ($openEnded) {
                // Açık uçlu: the student's own text and the teacher's points; there is no answer key.
                $options = [];
                $selected = $this->writtenText($attempt->getUser(), $attempt, $item);
                $correct = '';
            } else {
                $options = $this->optionTexts($item, $questionRevision);
                $selected = $this->selectedText($attempt->getUser(), $attempt, $item, $options);
                $correct = $this->correctText($questionRevision, $options);
                if (null === $correct) {
                    return null;
                }
            }
            $questions[] = [
                'position' => $item->getPresentationPosition(),
                'stem' => QuestionPlainText::lines($questionRevision->getStemContent()),
                'stem_blocks' => QuestionContentView::blocks($questionRevision->getStemContent(), $imageNote),
                'options' => array_values($options),
                'student_answer' => $selected ?? '',
                'correct_answer' => $correct,
                'label' => $openEnded ? $this->manualLabel($score) : $this->label($score->getOutcome()),
                'open_ended' => $openEnded,
                'awarded' => $this->presentation->points($score->getAwardedPoints()) ?? '0',
                'explanation' => QuestionPlainText::lines($questionRevision->getExplanationContent()),
                'explanation_blocks' => QuestionContentView::blocks($questionRevision->getExplanationContent(), $imageNote),
                'points' => $this->presentation->points($item->getPoints()) ?? '0',
            ];
        }

        return [
            'title' => $revision->getTitle(),
            'correct' => $run->getCorrectCount(),
            'incorrect' => $run->getIncorrectCount(),
            'unanswered' => $run->getUnansweredCount(),
            'earned' => $this->presentation->points($run->getFinalPoints()) ?? '0',
            'total' => $this->presentation->points($run->getMaximumPoints()) ?? '0',
            'percentage' => $this->presentation->percent($run->getPercentage()) ?? '%0',
            'questions' => $questions,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function optionTexts(AssessmentAttemptItem $item, QuestionRevision $revision): array
    {
        $byKey = [];
        foreach ($this->options->findByRevision($revision) as $option) {
            $byKey[$option->getStableKey()] = implode(' ', QuestionPlainText::lines($option->getContent()));
        }
        $order = $item->getOptionOrderJson();
        $texts = [];
        if (\is_array($order) && [] !== $order) {
            foreach ($order as $key) {
                if (!isset($byKey[$key])) {
                    continue;
                }
                $texts[$key] = $byKey[$key];
            }

            return $texts;
        }

        return $byKey;
    }

    /**
     * @param array<string, string> $options
     */
    private function selectedText(User $student, AssessmentAttempt $attempt, AssessmentAttemptItem $item, array $options): ?string
    {
        $answer = $this->answers->findAnswer($attempt->getId(), $item->getId());
        if (!$answer instanceof AssessmentAttemptAnswer) {
            return null;
        }
        $payload = $this->answerReader->readForOwner($answer, $student);
        $key = $payload['selectedStableKey'] ?? null;
        if (!\is_string($key) || !isset($options[$key])) {
            return null;
        }

        return $options[$key];
    }

    /**
     * @param array<string, string> $options
     */
    private function correctText(QuestionRevision $revision, array $options): ?string
    {
        $key = $this->answerKeys->findOneByRevision($revision);
        if (!$key instanceof QuestionAnswerKey) {
            return null;
        }
        try {
            $this->hasher->verify(
                $key->getAnswerIntegrityHmac(),
                $key->getAnswerPayload(),
                $key->getAnswerType(),
                $revision->getId(),
            );
        } catch (QuestionException) {
            return null;
        }
        $stable = $key->getAnswerPayload()['correctStableKey'] ?? null;
        if (!\is_string($stable) || !isset($options[$stable])) {
            return null;
        }

        return $options[$stable];
    }

    private function writtenText(User $student, AssessmentAttempt $attempt, AssessmentAttemptItem $item): ?string
    {
        $answer = $this->answers->findAnswer($attempt->getId(), $item->getId());
        if (!$answer instanceof AssessmentAttemptAnswer) {
            return null;
        }
        $text = $this->answerReader->readForOwner($answer, $student)['text'] ?? null;

        return \is_string($text) ? $text : null;
    }

    private function manualLabel(AssessmentItemScore $score): string
    {
        if (ItemScoreOutcome::Unanswered === $score->getOutcome()) {
            return 'Boş';
        }
        $awarded = $score->getAwardedPoints();
        $maximum = $score->getMaximumPoints();
        if (!is_numeric($awarded) || !is_numeric($maximum)) {
            return 'Yanlış';
        }
        if (0 === bccomp($awarded, $maximum, 2)) {
            return 'Doğru';
        }

        return 1 === bccomp($awarded, '0', 2) ? 'Kısmen doğru' : 'Yanlış';
    }

    private function label(ItemScoreOutcome $outcome): string
    {
        return match ($outcome) {
            ItemScoreOutcome::Correct => 'Doğru',
            ItemScoreOutcome::Unanswered => 'Boş',
            ItemScoreOutcome::Incorrect, ItemScoreOutcome::Invalid => 'Yanlış',
            ItemScoreOutcome::ManualPending, ItemScoreOutcome::ManuallyGraded => 'Yanlış',
        };
    }
}
