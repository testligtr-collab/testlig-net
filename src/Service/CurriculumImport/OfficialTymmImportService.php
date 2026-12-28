<?php

declare(strict_types=1);

namespace App\Service\CurriculumImport;

use App\Entity\CurriculumLearningOutcome;
use App\Entity\CurriculumOutcomeThemeLink;
use App\Entity\CurriculumProgram;
use App\Entity\Subject;
use App\Entity\User;
use App\Enum\GradeLevel;
use App\Enum\SubjectStatus;
use App\Exception\CurriculumImportException;
use App\Repository\CurriculumProgramRepository;
use App\Repository\SubjectRepository;
use App\Repository\UserRepository;
use App\Service\CurriculumLearningOutcomeManager;
use App\Service\CurriculumProgramManager;
use App\Service\CurriculumTopicManager;
use App\Service\CurriculumUnitManager;
use App\Service\InstitutionNameNormalizer;
use App\Service\SubjectManager;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Plans and applies the TYMM-2026 grade 1-12 program files as DRAFT programs.
 *
 * - A program that already exists (any status) is left untouched ("mevcut").
 * - mat_grade1_tymm is the verified grade-1 program and is always skipped.
 * - A missing subject is created; a subject whose name is already used by another
 *   code is a conflict and that program is not imported.
 * - Each program is written in its own transaction; nothing is published.
 */
final class OfficialTymmImportService
{
    public const VERIFIED_PROGRAM_CODES = ['mat_grade1_tymm'];
    public const REASON = 'tymm_official_import';

    public const STATE_NEW = 'yeni';
    public const STATE_EXISTS = 'mevcut';
    public const STATE_SKIPPED = 'atlandi';
    public const STATE_CONFLICT = 'cakisma';

    private const LOCK_KEY = 'app.curriculum.tymm_official_import';

    public function __construct(
        private readonly OfficialTymmProgramYamlLoader $loader,
        private readonly SubjectRepository $subjects,
        private readonly CurriculumProgramRepository $programs,
        private readonly UserRepository $users,
        private readonly SubjectManager $subjectManager,
        private readonly CurriculumProgramManager $programManager,
        private readonly CurriculumUnitManager $unitManager,
        private readonly CurriculumTopicManager $topicManager,
        private readonly CurriculumLearningOutcomeManager $outcomeManager,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
        private readonly LockFactory $lockFactory,
        private readonly InstitutionNameNormalizer $nameNormalizer,
    ) {
    }

    /**
     * @param array<string, OfficialTymmProgramDocument> $documents keyed by "<subject>/grade-<n>.yaml"
     * @param list<string>                               $paths
     *
     * @return array{rows: list<array{key: string, document: OfficialTymmProgramDocument, state: string, subjectNew: bool, note: string}>, plan: string}
     */
    public function plan(array $documents, array $paths): array
    {
        $rows = [];
        $subjectSeen = [];
        foreach ($documents as $key => $document) {
            [$state, $subjectNew, $note] = $this->stateFor($document);
            if ($subjectNew && isset($subjectSeen[$document->subjectCode])) {
                $subjectNew = false;
            }
            if ($subjectNew) {
                $subjectSeen[$document->subjectCode] = true;
            }
            $rows[] = ['key' => $key, 'document' => $document, 'state' => $state, 'subjectNew' => $subjectNew, 'note' => $note];
        }
        $parts = [$this->loader->fingerprint($paths)];
        foreach ($rows as $row) {
            $parts[] = $row['key'].'='.$row['state'];
        }

        return ['rows' => $rows, 'plan' => hash('sha256', implode("\n", $parts))];
    }

    /**
     * @param array<string, OfficialTymmProgramDocument> $documents
     * @param list<string>                               $paths
     *
     * @return array{created: list<string>, counts: array{ders: int, program: int, unite: int, konu: int, kazanim: int, bag: int}, remaining: int}
     */
    public function apply(array $documents, array $paths, string $expectedPlan, int $limit = \PHP_INT_MAX): array
    {
        $lock = $this->lockFactory->createLock(self::LOCK_KEY, 1800.0);
        if (!$lock->acquire()) {
            throw CurriculumImportException::conflict('TYMM içe aktarma kilidi alınamadı.');
        }

        try {
            $plan = $this->plan($documents, $paths);
            if (!hash_equals($plan['plan'], $expectedPlan)) {
                throw CurriculumImportException::conflict('Plan değişti; önce dry-run çalıştırıp yeni plan parmak izini kullan.');
            }
            $actor = $this->users->findOneActiveVerifiedSuperAdmin();
            if (!$actor instanceof User) {
                throw CurriculumImportException::notFound('Aktif doğrulanmış SuperAdmin bulunamadı.');
            }

            $counts = ['ders' => 0, 'program' => 0, 'unite' => 0, 'konu' => 0, 'kazanim' => 0, 'bag' => 0];
            $created = [];
            $actorId = $actor->getId();
            $remaining = 0;
            foreach ($plan['rows'] as $row) {
                if (self::STATE_NEW !== $row['state']) {
                    continue;
                }
                if ($counts['program'] >= $limit) {
                    ++$remaining;
                    continue;
                }
                if ($counts['program'] > 0) {
                    // Keep memory flat across hundreds of programs: each program is its own transaction.
                    $this->entityManager->clear();
                    $actor = $this->users->find($actorId);
                    if (!$actor instanceof User) {
                        throw CurriculumImportException::notFound('Aktif doğrulanmış SuperAdmin bulunamadı.');
                    }
                }
                $document = $row['document'];
                $subject = $this->subjects->findOneByCode($document->subjectCode);
                if (!$subject instanceof Subject) {
                    $subject = $this->subjectManager->create($actor, $document->subjectCode, $document->subjectName, self::REASON);
                    ++$counts['ders'];
                }
                $result = $this->importProgram($document, $subject, $actor);
                ++$counts['program'];
                $counts['unite'] += $result['unite'];
                $counts['konu'] += $result['konu'];
                $counts['kazanim'] += $result['kazanim'];
                $counts['bag'] += $result['bag'];
                $created[] = $row['key'];
            }

            return ['created' => $created, 'counts' => $counts, 'remaining' => $remaining];
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{0: string, 1: bool, 2: string}
     */
    private function stateFor(OfficialTymmProgramDocument $document): array
    {
        $subject = $this->subjects->findOneByCode($document->subjectCode);
        if (\in_array($document->programCode, self::VERIFIED_PROGRAM_CODES, true)) {
            return [self::STATE_SKIPPED, false, 'doğrulanmış 1. sınıf programı'];
        }
        if (null === $subject) {
            if ($this->subjects->existsWithSlug($this->slug($document->subjectName))) {
                return [self::STATE_CONFLICT, false, 'aynı adlı ders başka kodla var'];
            }

            return [self::STATE_NEW, true, ''];
        }
        if (SubjectStatus::Active !== $subject->getStatus()) {
            return [self::STATE_CONFLICT, false, 'ders aktif değil'];
        }
        $exists = $this->programs->existsWithIdentity(
            $subject,
            GradeLevel::from($document->gradeLevel),
            $document->programCode,
            $document->programVersion,
        );

        return [$exists ? self::STATE_EXISTS : self::STATE_NEW, false, ''];
    }

    /**
     * @return array{unite: int, konu: int, kazanim: int, bag: int}
     */
    private function importProgram(OfficialTymmProgramDocument $document, Subject $subject, User $actor): array
    {
        /** @var array{unite: int, konu: int, kazanim: int, bag: int} $counts */
        $counts = $this->entityManager->wrapInTransaction(function () use ($document, $subject, $actor): array {
            $program = $this->programManager->createDraft(
                $subject,
                $actor,
                GradeLevel::from($document->gradeLevel),
                $document->programCode,
                \sprintf('%s %d. Sınıf (%s)', $document->subjectName, $document->gradeLevel, $document->programVersion),
                $document->programVersion,
                self::REASON,
            );

            $outcomeByCode = [];
            foreach ($document->outcomes as $outcome) {
                $outcomeByCode[$outcome['officialCode']] = $outcome;
            }

            $counts = ['unite' => 0, 'konu' => 0, 'kazanim' => 0, 'bag' => 0];
            /** @var array<string, CurriculumLearningOutcome> $created */
            $created = [];
            $now = \DateTimeImmutable::createFromInterface($this->clock->now());
            foreach ($document->themes as $theme) {
                $code = 'tema_'.$theme['position'];
                $unit = $this->unitManager->create($program, $actor, $code, $theme['title'], $theme['position'], self::REASON);
                ++$counts['unite'];
                $topic = $this->topicManager->createRoot($unit, $actor, $code, $theme['title'], 1, self::REASON);
                ++$counts['konu'];

                $topicPosition = 0;
                foreach ($theme['outcomes'] as $index => $link) {
                    $officialCode = $link['officialCode'];
                    if (!isset($created[$officialCode])) {
                        $source = $outcomeByCode[$officialCode];
                        $created[$officialCode] = $this->outcomeManager->create(
                            $topic,
                            $actor,
                            $source['code'],
                            $source['description'],
                            ++$topicPosition,
                            self::REASON,
                        );
                        ++$counts['kazanim'];
                    }
                    $this->entityManager->persist(CurriculumOutcomeThemeLink::create(
                        $created[$officialCode],
                        $unit,
                        $officialCode,
                        $index + 1,
                        $link['components'],
                        $now,
                    ));
                    ++$counts['bag'];
                }
            }
            $this->entityManager->flush();
            $this->assertProgramComplete($program, $document, $counts);

            return $counts;
        });

        return $counts;
    }

    /**
     * @param array{unite: int, konu: int, kazanim: int, bag: int} $counts
     */
    private function assertProgramComplete(CurriculumProgram $program, OfficialTymmProgramDocument $document, array $counts): void
    {
        if ($counts['unite'] !== \count($document->themes)
            || $counts['kazanim'] !== \count($document->outcomes)
            || $counts['bag'] !== $document->linkCount()) {
            throw CurriculumImportException::conflict('Program eksik içe aktarıldı: '.$program->getCode());
        }
    }

    private function slug(string $name): string
    {
        return $this->nameNormalizer->normalize($name)['slug'];
    }
}
