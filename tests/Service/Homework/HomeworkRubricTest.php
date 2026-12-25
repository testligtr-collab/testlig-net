<?php

declare(strict_types=1);

namespace App\Tests\Service\Homework;

use App\Service\Homework\HomeworkRubric;
use PHPUnit\Framework\TestCase;

final class HomeworkRubricTest extends TestCase
{
    public function testParsesLinesAndFormatsThemBack(): void
    {
        $rubric = HomeworkRubric::parse("  Konu anlatımı |10\r\n\r\nÖrnekler   ve   çizim | 5 \n");
        self::assertSame([['name' => 'Konu anlatımı', 'max' => 10], ['name' => 'Örnekler ve çizim', 'max' => 5]], $rubric);
        self::assertSame("Konu anlatımı | 10\nÖrnekler ve çizim | 5", HomeworkRubric::format($rubric));
        self::assertNull(HomeworkRubric::parse(" \n "));
        self::assertSame('', HomeworkRubric::format(null));
    }

    public function testRejectsBadLines(): void
    {
        foreach (['Konu anlatımı', 'Konu | 0', 'Konu | 101', 'K | 5', "Konu | 5\nkonu | 3", implode("\n", array_map(static fn (int $i): string => 'Ölçüt '.$i.' | 1', range(1, 11)))] as $raw) {
            try {
                HomeworkRubric::parse($raw);
                self::fail('Must reject: '.$raw);
            } catch (\InvalidArgumentException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function testScoresStayInsideEachCriterion(): void
    {
        $criteria = [['name' => 'A ölçütü', 'max' => 10], ['name' => 'B ölçütü', 'max' => 5]];
        self::assertSame(
            ['criteria' => [['name' => 'A ölçütü', 'max' => 10, 'score' => 10], ['name' => 'B ölçütü', 'max' => 5, 'score' => 0]], 'total' => 10, 'max_total' => 15],
            HomeworkRubric::scores($criteria, ['10', '0']),
        );
        foreach ([['11', '0'], ['5'], ['5', '-1'], ['5', '2.5'], ['5', ['x']]] as $raw) {
            try {
                HomeworkRubric::scores($criteria, $raw);
                self::fail('Must reject a score outside the rubric.');
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString('puan', $exception->getMessage());
            }
        }
    }
}
