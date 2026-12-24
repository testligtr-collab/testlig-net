<?php

declare(strict_types=1);

namespace App\Command;

use App\Report\OutcomeMasteryProjector;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Görev 84: nightly consistency rebuild of outcome_mastery_snapshots.
 * --dry-run only counts the students that would be rebuilt.
 */
#[AsCommand(name: 'app:reports:rebuild', description: 'Rebuild learning outcome mastery snapshots from released results and practice.')]
final class ReportsRebuildCommand extends Command
{
    private const BATCH = 200;

    public function __construct(private readonly OutcomeMasteryProjector $projector)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Count students without writing.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');
        $after = null;
        $students = 0;
        $rows = 0;
        do {
            $batch = $this->projector->studentsWithScores($after, self::BATCH);
            foreach ($batch as $userId) {
                ++$students;
                if (!$dryRun) {
                    $rows += $this->projector->rebuildForUser($userId);
                }
                $after = $userId;
            }
        } while (self::BATCH === \count($batch));

        $io->success($dryRun
            ? \sprintf('Dry run: %d students would be rebuilt.', $students)
            : \sprintf('Rebuilt %d students, %d outcome rows.', $students, $rows));

        return Command::SUCCESS;
    }
}
