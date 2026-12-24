<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\ActiveVerifiedUserPolicy;
use App\Service\EmailNormalizer;
use App\Tigi\TigiSeedService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(
    name: 'app:tigi:seed',
    description: 'Load the committed Tigi knowledge base (dry-run by default). Existing source ids are kept.',
)]
final class TigiSeedCommand extends Command
{
    public function __construct(
        private readonly TigiSeedService $seed,
        private readonly UserRepository $users,
        private readonly EmailNormalizer $emails,
        private readonly ActiveVerifiedUserPolicy $actors,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('file', null, InputOption::VALUE_REQUIRED, 'Absolute or project-relative JSON path')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Report planned inserts without writing')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Insert missing answers, chips, and settings')
            ->addOption('actor-email', null, InputOption::VALUE_REQUIRED, 'Active verified SuperAdmin email, required for --apply')
            ->setHelp(
                <<<'HELP'
Default mode is dry-run. Existing source ids are never overwritten.

  php bin/console app:tigi:seed
  php bin/console app:tigi:seed --apply --actor-email=admin@example.com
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
            $path = $this->path($input->getOption('file'));
            $actor = $apply ? $this->actor($input->getOption('actor-email')) : null;
            $report = $this->seed->run($path, $apply, $actor);
        } catch (\Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        $io->writeln('yanit_eklenecek: '.$report['answers_created']);
        $io->writeln('yanit_atlanan: '.$report['answers_skipped']);
        $io->writeln('cip_eklenecek: '.$report['chips_created']);
        $io->writeln('cip_atlanan: '.$report['chips_skipped']);
        $io->writeln('ayar_eklenecek: '.$report['settings_created']);
        $io->writeln('ayar_atlanan: '.$report['settings_skipped']);
        $io->writeln('onay_bekleyen: '.$report['needs_review']);
        if (!$apply) {
            $io->writeln('dry-run: veritabanina yazilmadi');
        }

        return Command::SUCCESS;
    }

    private function path(mixed $file): string
    {
        if (!\is_string($file) || '' === trim($file)) {
            return $this->seed->defaultFile();
        }
        $file = trim($file);
        if (is_file($file)) {
            return $file;
        }
        $relative = $this->projectDir.\DIRECTORY_SEPARATOR.str_replace(['/', '\\'], \DIRECTORY_SEPARATOR, $file);
        if (is_file($relative)) {
            return $relative;
        }

        throw new \InvalidArgumentException('Tigi seed file was not found.');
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
