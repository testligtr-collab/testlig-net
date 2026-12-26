<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\GuestExamRun;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * M02 misafir denemesi: the cookie lives 30 days, so older runs can never be claimed. Deletes them.
 */
#[AsCommand(name: 'app:guest-exam:purge', description: '30 günden eski misafir deneme kayıtlarını siler.')]
final class GuestExamPurgeCommand extends Command
{
    public const RETENTION = '-30 days';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Yalnız say, silme.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $cutoff = \DateTimeImmutable::createFromInterface($this->clock->now())->modify(self::RETENTION);
        $count = (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(g.id)')
            ->from(GuestExamRun::class, 'g')
            ->where('g.startedAt < :cutoff')
            ->setParameter('cutoff', $cutoff)
            ->getQuery()
            ->getSingleScalarResult();
        if (!$input->getOption('dry-run') && $count > 0) {
            $this->entityManager->createQueryBuilder()
                ->delete(GuestExamRun::class, 'g')
                ->where('g.startedAt < :cutoff')
                ->setParameter('cutoff', $cutoff)
                ->getQuery()
                ->execute();
        }
        $output->writeln(\sprintf('guest_exam_purge older_than_30_days=%d%s', $count, $input->getOption('dry-run') ? ' dry_run=1' : ''));

        return Command::SUCCESS;
    }
}
