<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\OfficialTymmImportCommand;
use App\Repository\CurriculumProgramRepository;
use App\Repository\SubjectRepository;
use App\Service\CurriculumImport\OfficialTymmProgramYamlLoader;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class OfficialTymmImportCommandTest extends TestCase
{
    public function testAllPlanCountsEveryProgramAndSkipsVerifiedGradeOneMathematics(): void
    {
        $tester = $this->tester();
        $tester->execute(['--all' => true]);
        $display = $tester->getDisplay();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $display);
        self::assertStringContainsString('program: 47', $display);
        self::assertStringContainsString('atlanan: 1', $display);
        self::assertStringContainsString('ders: 12', $display);
        self::assertStringContainsString('unite: 307', $display);
        self::assertStringContainsString('kazanim: 2374', $display);
        self::assertMatchesRegularExpression('/plan: [a-f0-9]{64}/', $display);
        self::assertStringContainsString('mod: dry-run', $display);
    }

    public function testSingleFilePlanAndBadArguments(): void
    {
        $tester = $this->tester();
        $tester->execute(['--file' => 'fen_bilimleri/grade-5.yaml']);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('kazanim: 27', $tester->getDisplay());

        $tester->execute(['--file' => '../../etc/passwd']);
        self::assertSame(Command::INVALID, $tester->getStatusCode());

        $tester->execute([]);
        self::assertSame(Command::INVALID, $tester->getStatusCode());

        $tester->execute(['--all' => true, '--file' => 'fen_bilimleri/grade-5.yaml']);
        self::assertSame(Command::INVALID, $tester->getStatusCode());
    }

    private function tester(): CommandTester
    {
        $subjects = $this->createStub(SubjectRepository::class);
        $subjects->method('findOneByCode')->willReturn(null);
        $programs = $this->createStub(CurriculumProgramRepository::class);
        $programs->method('existsWithIdentity')->willReturn(false);

        return new CommandTester(new OfficialTymmImportCommand(
            new OfficialTymmProgramYamlLoader(),
            $subjects,
            $programs,
            \dirname(__DIR__, 2),
        ));
    }
}
