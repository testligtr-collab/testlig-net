<?php

declare(strict_types=1);

namespace App\Command;

use App\Exception\CurriculumImportException;
use App\Service\CurriculumImport\OfficialTymmImportService;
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
    description: 'Plan or apply the TYMM-2026 grade 1-12 official outcome import as draft programs.',
)]
final class OfficialTymmImportCommand extends Command
{
    /** Already completed from the verified PDF fixture by app:curriculum:reconcile-official-program. */
    public const VERIFIED_PROGRAM_CODES = OfficialTymmImportService::VERIFIED_PROGRAM_CODES;

    public function __construct(
        private readonly OfficialTymmProgramYamlLoader $loader,
        private readonly OfficialTymmImportService $importer,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('file', null, InputOption::VALUE_REQUIRED, 'One program file, e.g. fen_bilimleri/grade-5.yaml')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Every file under '.OfficialTymmProgramYamlLoader::RELATIVE_DIR)
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Write the plan as draft programs')
            ->addOption('plan', null, InputOption::VALUE_REQUIRED, 'Plan fingerprint printed by the dry-run; required with --apply')
            ->setHelp(
                <<<'HELP'
Reads data/curriculum/meb/tymm-2026/full. Default mode is dry-run: it prints what would be
created (subjects, draft programs, units = themes, topics = one per theme, learning outcomes,
theme-outcome links) and a plan fingerprint, and writes nothing.

--apply --plan=<fingerprint> writes only programs marked "yeni", each in its own transaction,
as DRAFT. Nothing is published. Existing programs are left untouched; mat_grade1_tymm is the
verified grade-1 program and is always skipped. A second apply is a no-op.
HELP
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dir = $this->projectDir.'/'.OfficialTymmProgramYamlLoader::RELATIVE_DIR;
        $file = $input->getOption('file');
        $all = (bool) $input->getOption('all');
        $apply = (bool) $input->getOption('apply');
        $expectedPlan = $input->getOption('plan');
        if ($all === (\is_string($file) && '' !== trim($file))) {
            $io->error('Pass exactly one of --file or --all.');

            return Command::INVALID;
        }
        if ($apply && (!\is_string($expectedPlan) || 1 !== preg_match('/^[a-f0-9]{64}$/', $expectedPlan))) {
            $io->error('--apply requires --plan=<64 hex> from the dry-run.');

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

            $plan = $this->importer->plan($documents, $paths);
        } catch (CurriculumImportException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        $rows = [];
        $totals = ['ders' => 0, 'program' => 0, 'unite' => 0, 'konu' => 0, 'kazanim' => 0, 'bag' => 0, 'atlanan' => 0, 'mevcut' => 0, 'cakisma' => 0];
        foreach ($plan['rows'] as $row) {
            $document = $row['document'];
            if ($row['subjectNew']) {
                ++$totals['ders'];
            }
            switch ($row['state']) {
                case OfficialTymmImportService::STATE_NEW:
                    ++$totals['program'];
                    $totals['unite'] += \count($document->themes);
                    $totals['konu'] += \count($document->themes);
                    $totals['kazanim'] += \count($document->outcomes);
                    $totals['bag'] += $document->linkCount();
                    break;
                case OfficialTymmImportService::STATE_SKIPPED:
                    ++$totals['atlanan'];
                    break;
                case OfficialTymmImportService::STATE_EXISTS:
                    ++$totals['mevcut'];
                    break;
                default:
                    ++$totals['cakisma'];
            }
            $rows[] = $this->row($row['key'], $document, $row['state'], $row['note']);
        }

        $io->table(['dosya', 'program', 'tema', 'kazanım', 'tema-kazanım', 'durum'], $rows);
        foreach ($totals as $label => $value) {
            $output->writeln($label.': '.$value);
        }
        $output->writeln('plan: '.$plan['plan']);

        if (!$apply) {
            $output->writeln('mod: dry-run (veri tabanına yazılmadı)');

            return Command::SUCCESS;
        }

        try {
            $result = $this->importer->apply($documents, $paths, $expectedPlan);
        } catch (CurriculumImportException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
        foreach ($result['counts'] as $label => $value) {
            $output->writeln('olusturulan_'.$label.': '.$value);
        }
        $output->writeln('mod: apply (taslak programlar yazıldı, yayın yok)');

        return Command::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function row(string $key, OfficialTymmProgramDocument $document, string $state, string $note): array
    {
        return [
            $key,
            $document->programCode,
            (string) \count($document->themes),
            (string) \count($document->outcomes),
            (string) $document->linkCount(),
            '' === $note ? $state : $state.' ('.$note.')',
        ];
    }
}
