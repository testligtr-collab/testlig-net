<?php

declare(strict_types=1);

namespace App\Tests\Command;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class OfficialTymmImportCommandTest extends KernelTestCase
{
    public function testAllPlanCountsEveryProgramAndSkipsVerifiedGradeOneMathematics(): void
    {
        $tester = $this->tester();
        $tester->execute(['--all' => true]);
        $display = $tester->getDisplay();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $display);
        // Other tests may leave subjects such as "Fen Bilimleri" under their own codes in the
        // shared test database; those programs then plan as conflicts instead of new.
        $totals = [];
        foreach (['program', 'mevcut', 'cakisma', 'atlanan'] as $label) {
            $matches = [];
            self::assertSame(1, preg_match('/^'.$label.': (\d+)$/m', $display, $matches), $label);
            $totals[$label] = (int) ($matches[1] ?? -1);
        }
        self::assertSame(337, array_sum($totals));
        self::assertSame(1, $totals['atlanan']);
        self::assertStringContainsString('matematik/grade-1.yaml', $display);
        self::assertMatchesRegularExpression('/turkce\/grade-5\.yaml\s+\S+\s+6\s+80\s+161/', $display);
        self::assertMatchesRegularExpression('/plan: [a-f0-9]{64}/', $display);
        self::assertStringContainsString('mod: dry-run', $display);
    }

    public function testSingleFilePlanAndBadArguments(): void
    {
        $tester = $this->tester();
        $tester->execute(['--file' => 'fen_bilimleri/grade-5.yaml']);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertMatchesRegularExpression('/fen_bilimleri\/grade-5\.yaml\s+fen_grade5_tymm\s+7\s+27\s+27/', $tester->getDisplay());

        $tester->execute(['--file' => '../../etc/passwd']);
        self::assertSame(Command::INVALID, $tester->getStatusCode());

        $tester->execute([]);
        self::assertSame(Command::INVALID, $tester->getStatusCode());

        $tester->execute(['--all' => true, '--file' => 'fen_bilimleri/grade-5.yaml']);
        self::assertSame(Command::INVALID, $tester->getStatusCode());

        $tester->execute(['--file' => 'fen_bilimleri/grade-5.yaml', '--apply' => true]);
        self::assertSame(Command::INVALID, $tester->getStatusCode());

        $tester->execute(['--file' => 'fen_bilimleri/grade-5.yaml', '--apply' => true, '--plan' => str_repeat('0', 64)]);
        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Plan', $tester->getDisplay());
    }

    private function tester(): CommandTester
    {
        self::bootKernel();
        $kernel = self::$kernel;
        self::assertNotNull($kernel);

        return new CommandTester((new Application($kernel))->find('app:curriculum:import-official-tymm'));
    }
}
