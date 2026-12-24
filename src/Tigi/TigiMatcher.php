<?php

declare(strict_types=1);

namespace App\Tigi;

use App\Enum\TigiSection;

/**
 * Scores prepared answers with the Görev 85 matching rules.
 *
 * Keyword hits add 2 + length/6. Title words longer than 3 letters add 1.
 * Answers whose keyword/title score is below 2 are dropped. Role-section answers
 * then receive +1.5 so they win over a general answer with the same score.
 */
final class TigiMatcher
{
    /**
     * @param list<TigiMatchCandidate> $candidates
     */
    public function match(string $question, array $candidates, ?TigiSection $roleSection = null): ?TigiMatchCandidate
    {
        $normalized = TigiText::normalize($question);
        if ('' === $normalized) {
            return null;
        }

        $best = null;
        $bestScore = 0.0;
        foreach ($candidates as $candidate) {
            $score = $this->score($normalized, $candidate, $roleSection);
            if (null === $score) {
                continue;
            }
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $candidate;
            }
        }

        return $best;
    }

    private function score(string $normalizedQuestion, TigiMatchCandidate $candidate, ?TigiSection $roleSection): ?float
    {
        $base = 0.0;
        foreach ($candidate->keywords as $keyword) {
            $normalizedKeyword = TigiText::normalize($keyword);
            if ('' !== $normalizedKeyword && str_contains($normalizedQuestion, $normalizedKeyword)) {
                $base += 2 + (mb_strlen($normalizedKeyword) / 6);
            }
        }

        $titleWords = [];
        foreach (explode(' ', TigiText::normalize($candidate->question)) as $word) {
            if (mb_strlen($word) > 3) {
                $titleWords[$word] = true;
            }
        }
        foreach (explode(' ', $normalizedQuestion) as $word) {
            if (mb_strlen($word) > 3 && isset($titleWords[$word])) {
                ++$base;
            }
        }

        if ($base < 2) {
            return null;
        }

        if (null !== $roleSection && $candidate->section === $roleSection) {
            $base += 1.5;
        }

        return $base;
    }
}
