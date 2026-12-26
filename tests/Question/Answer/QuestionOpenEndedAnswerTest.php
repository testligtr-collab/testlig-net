<?php

declare(strict_types=1);

namespace App\Tests\Question\Answer;

use App\Enum\ItemScoreOutcome;
use App\Enum\QuestionType;
use App\Exception\QuestionException;
use App\Question\Answer\QuestionTypeAnswerValidator;
use App\Question\Content\QuestionContentValidator;
use App\Scoring\AutomaticAnswerEvaluator;
use App\Scoring\DecimalScoreCalculator;
use PHPUnit\Framework\TestCase;

/**
 * Açık uçlu soru (M13-manual-review): a short-answer question with no answer key that the teacher grades.
 */
final class QuestionOpenEndedAnswerTest extends TestCase
{
    public function testManualGradingShortAnswerHasNoKeyAndScoresAsPendingManual(): void
    {
        $validator = new QuestionTypeAnswerValidator(new QuestionContentValidator());
        $normalized = $validator->validateAndNormalize(QuestionType::ShortAnswer, [], ['manualGrading' => true]);

        self::assertSame([], $normalized['options']);
        self::assertSame([], $normalized['answerPayload']['acceptedAnswers']);
        self::assertTrue($normalized['answerPayload']['manualGrading']);

        $evaluator = new AutomaticAnswerEvaluator(new DecimalScoreCalculator());
        $written = $evaluator->evaluate(QuestionType::ShortAnswer, $normalized['answerPayload'], ['version' => 1, 'answerType' => 'short_answer', 'text' => 'Fotosentez'], '5', '0');
        self::assertSame(ItemScoreOutcome::ManualPending, $written->outcome);
        $blank = $evaluator->evaluate(QuestionType::ShortAnswer, $normalized['answerPayload'], null, '5', '0');
        self::assertSame(ItemScoreOutcome::Unanswered, $blank->outcome);
    }

    public function testManualGradingCannotCarryAcceptedAnswersAndMustBeBoolean(): void
    {
        $validator = new QuestionTypeAnswerValidator(new QuestionContentValidator());
        $rejected = 0;
        $specs = [
            ['manualGrading' => true, 'acceptedAnswers' => ['x']],
            ['manualGrading' => 'yes'],
            [],
        ];
        foreach ($specs as $spec) {
            try {
                $validator->validateAndNormalize(QuestionType::ShortAnswer, [], $spec);
            } catch (QuestionException) {
                ++$rejected;
            }
        }
        self::assertSame(\count($specs), $rejected);
    }
}
