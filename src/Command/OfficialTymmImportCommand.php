<?php

declare(strict_types=1);

namespace App\Command;

use App\Enum\GradeLevel;
use App\Exception\CurriculumImportException;
use App\Repository\CurriculumProgramRepository;
use App\Repository\SubjectRepository;
use App\Service\CurriculumImport\OfficialTymmProgramDocument;
use App\Service\CurriculumImport\OfficialTymmProgramYamlLoader;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(
    name: 'app:curriculum:import-official-tymm',
    description: 'Plan the TYMM-2026 grade 1-8 official outcome import (dry-run only).',
)]
final class OfficialTymmImportCommand extends Command
{
    /** Already completed from the verified PDF fixture by app:curriculum:reconcile-official-program. */
    public const VERIFIED_PROGRAM_CODES = ['mat_grade1_tymm'];

    public function __construct(
        private readonly OfficialTymmProgramYamlLoader $loader,
        private readonly SubjectRepository $subjects,
        private readonly CurriculumProgramRepository $programs,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('file', null, InputOption::VALUE_REQUIRED, 'One program file, e.g. fen_bilimleri/grade-5.yaml')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Plan every file under '.OfficialTymmProgramYamlLoader::RELATIVE_DIR)
            ->setHelp(
                <<<'HELP'
Reads data/curriculum/meb/tymm-2026/full and prints what an import would create:
subjects, draft programs, units (themes), topics (one per theme) and learning outcomes,
plus a plan fingerprint. This command never writes to the database.
mat_grade1_tymm is reported as skipped: it is the verified, published grade-1 Matematik program.
HELP
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dir = $this->projectDir.'/'.OfficialTymmProgramYamlLoader::RELATIVE_DIR;
        $file = $input->getOption('file');
        $all = (bool) $input->getOption('all');
        if ($all === (\is_string($file) && '' !== trim($file))) {
            $io->error('Pass exactly one of --file or --all.');

            return Command::INVALID;
        }

        try {
            if ($all) {
                $documents = $this->loader->loadDirectory($dir);
                $paths = glob($dir.'/*/grade-*.yaml') ?: [];
            } else {
                \assert(\is_string($file));
                $relative = ltrim(str_replace('\\', '/', $file), '/');
                if (1 !== preg_match('#^[a-z_]+/grade-[1-8]\.yaml$#', $relative)) {
                    $io->error('--file must look like fen_bilimleri/grade-5.yaml');

                    return Command::INVALID;
                }
                $path = $dir.'/'.$relative;
                $documents = [$relative => $this->loader->loadFile($path)];
                $paths = [$path];
            }
        } catch (CurriculumImportException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        $rows = [];
        $totals = ['ders' => 0, 'program' => 0, 'unite' => 0, 'konu' => 0, 'kazanim' => 0, 'bag' => 0, 'atlanan' => 0, 'mevcut' => 0];
        $newSubjects = [];
        foreach ($documents as $key => $document) {
            [$state, $subjectNew] = $this->stateFor($document);
            if ($subjectNew) {
                $newSubjects[$document->subjectCode] = true;
            }
            if ('yeni' === $state) {
                ++$totals['program'];
                $totals['unite'] += \count($document->themes);
                $totals['konu'] += \count($document->themes);
                $totals['kazanim'] += \count($document->outcomes);
                $totals['bag'] += $document->linkCount();
            } elseif ('atlandi' === $state) {
                ++$totals['atlanan'];
            } else {
                ++$totals['mevcut'];
            }
            $rows[] = [$key, $document->programCode, (string) \count($document->themes), (string) \count($document->outcomes), (string) $document->linkCount(), $state];
        }
        $totals['ders'] = \count($newSubjects);

        $io->table(['dosya', 'program', 'tema', 'kazanım', 'tema-kazanım', 'durum'], $rows);
        foreach ($totals as $label => $value) {
            $output->writeln($label.': '.$value);
        }
        $output->writeln('plan: '.$this->loader->fingerprint($paths));
        $output->writeln('mod: dry-run (veri tabanına yazılmadı)');

        return Command::SUCCESS;
    }

    /**
     * @return array{0: string, 1: bool} [yeni|mevcut|atlandi, subject missing]
     */
    private function stateFor(OfficialTymmProgramDocument $document): array
    {
        $subject = $this->subjects->findOneByCode($document->subjectCode);
        if (\in_array($document->programCode, self::VERIFIED_PROGRAM_CODES, true)) {
            return ['atlandi', null === $subject];
        }
        if (null === $subject) {
            return ['yeni', true];
        }
        $grade = GradeLevel::from($document->gradeLevel);
        $exists = $this->programs->existsWithIdentity($subject, $grade, $document->programCode, $document->programVersion);

        return [$exists ? 'mevcut' : 'yeni', false];
    }
}
