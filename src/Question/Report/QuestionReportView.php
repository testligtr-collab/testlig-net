<?php

declare(strict_types=1);

namespace App\Question\Report;

use App\Entity\Question;
use App\Entity\QuestionReport;
use App\Question\Content\QuestionPlainText;
use App\Service\SitePage\SitePageText;

/**
 * Groups open reports by question for the review screens. Reporters stay anonymous.
 */
final class QuestionReportView
{
    /**
     * @param list<QuestionReport> $reports
     *
     * @return list<array{question: Question, code: string, grade: int, subject: string, stem: string, count: int, reasons: array<string, int>, notes: list<string>, latest: string}>
     */
    public static function groups(array $reports): array
    {
        $groups = [];
        foreach ($reports as $report) {
            $question = $report->getQuestion();
            $key = $question->getId()->toRfc4122();
            if (!isset($groups[$key])) {
                $lines = QuestionPlainText::lines($report->getQuestionRevision()->getStemContent());
                $stem = trim(implode(' ', $lines));
                $groups[$key] = [
                    'question' => $question,
                    'code' => $question->getCode(),
                    'grade' => $question->getGradeLevel()->value,
                    'subject' => $question->getSubject()->getName(),
                    'stem' => mb_strlen($stem) > 160 ? mb_substr($stem, 0, 157).'…' : $stem,
                    'count' => 0,
                    'reasons' => [],
                    'notes' => [],
                    'latest' => SitePageText::formatIstanbul($report->getCreatedAt()),
                ];
            }
            ++$groups[$key]['count'];
            $label = $report->getReason()->label();
            $groups[$key]['reasons'][$label] = ($groups[$key]['reasons'][$label] ?? 0) + 1;
            $note = $report->getNote();
            if (null !== $note && \count($groups[$key]['notes']) < 5) {
                $groups[$key]['notes'][] = $note;
            }
        }
        $list = array_values($groups);
        usort($list, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return $list;
    }
}
