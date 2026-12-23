<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\User;
use App\Interactive\InteractiveImportService;
use App\Repository\UserRepository;
use App\Service\ActiveVerifiedUserPolicy;
use App\Service\EmailNormalizer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:interactive:import',
    description: 'Import interactive game and simulation packages as drafts (dry-run by default).',
)]
final class InteractiveImportCommand extends Command
{
    public function __construct(
        private readonly InteractiveImportService $importer,
        private readonly UserRepository $users,
        private readonly EmailNormalizer $emails,
        private readonly ActiveVerifiedUserPolicy $actors,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('source', null, InputOption::VALUE_REQUIRED, 'Workshop or catalog directory')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Count packages and report unmatched subjects without writing')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Create missing platform drafts')
            ->addOption('actor-email', null, InputOption::VALUE_REQUIRED, 'Active verified SuperAdmin email, required for --apply')
            ->setHelp(
                <<<'HELP'
Default mode is dry-run. --dry-run writes nothing.
--apply creates missing LearningContent drafts and does not publish.
The same source key is not copied twice.

  php bin/console app:interactive:import --source=.cursor/oyun-sim --dry-run
HELP
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $apply = (bool) $input->getOption('apply');
        $dryRun = (bool) $input->getOption('dry-run');
        if ($apply && $dryRun) {
            $io->error('Use either --dry-run or --apply.');

            return Command::FAILURE;
        }

        try {
            $source = $input->getOption('source');
            $source = \is_string($source) && '' !== $source ? $source : $this->importer->defaultSource();
            $actor = $apply ? $this->actor($input->getOption('actor-email')) : null;
            $report = $this->importer->run($source, $apply, $actor);
        } catch (\Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        $io->writeln('oyun: '.$report['games']);
        $io->writeln('simulasyon: '.$report['simulations']);
        $io->writeln('gorev: '.$report['tasks']);
        $io->writeln('olusturulan: '.$report['created']);
        $io->writeln('atlanan: '.$report['skipped']);
        if ([] === $report['unmatchedSubjects']) {
            $io->writeln('eslesmeyen ders: yok');
        } else {
            $io->writeln('eslesmeyen ders:');
            foreach ($report['unmatchedSubjects'] as $subject) {
                $io->writeln('- '.$subject);
            }
        }
        if (!$apply) {
            $io->writeln('dry-run: veritabanina yazilmadi');
        }

        return Command::SUCCESS;
    }

    private function actor(mixed $email): User
    {
        if (!\is_string($email) || '' === trim($email)) {
            throw new \InvalidArgumentException('--actor-email is required for --apply.');
        }
        $normalized = $this->emails->normalizePair($email);
        $user = $this->users->findOneByNormalizedEmail($normalized['normalizedEmail']);
        if (!$user instanceof User || !$this->actors->isActiveVerifiedSuperAdmin($user)) {
            throw new \InvalidArgumentException('Actor must be an active verified SuperAdmin.');
        }

        return $user;
    }
}
