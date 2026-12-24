<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\PersonalWorkspace\PersonalWorkspacePurger;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Görev 83: purge personal teacher workspaces closed for 90 days. Lists only, unless --apply.
 */
#[AsCommand(name: 'app:personal-workspace:purge', description: 'Purge personal teacher workspaces whose 90-day closure period ended.')]
final class PersonalWorkspacePurgeCommand extends Command
{
    public function __construct(private readonly PersonalWorkspacePurger $purger)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('apply', null, InputOption::VALUE_NONE, 'Delete. Without it the command only lists what is due.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $apply = (bool) $input->getOption('apply');
        $due = $this->purger->due();
        foreach ($due as $institution) {
            if (!$apply) {
                $io->writeln(\sprintf('due %s (closed until %s)', $institution->getId()->toRfc4122(), $institution->getClosurePurgeAfter()?->format('Y-m-d') ?? '-'));
                continue;
            }
            $result = $this->purger->purge($institution);
            $io->writeln(\sprintf(
                'purged %s: tests=%d questions=%d kept=%d images=%d',
                $institution->getId()->toRfc4122(),
                $result['deleted_tests'],
                $result['deleted_questions'],
                $result['kept_questions'],
                $result['deleted_images'],
            ));
        }
        $io->success($apply ? \sprintf('Purged %d workspaces.', \count($due)) : \sprintf('Dry run: %d workspaces are due. Use --apply to purge.', \count($due)));

        return Command::SUCCESS;
    }
}
