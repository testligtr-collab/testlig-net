<?php

declare(strict_types=1);

namespace App\DataImport;

use App\Dto\SecurityAuditContext;
use App\Entity\User;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Exception\CatalogException;
use App\Exception\CurriculumImportException;
use App\Interactive\InteractiveImportService;
use App\School\AdminSchoolListService;
use App\School\SchoolListException;
use App\Service\ActiveVerifiedUserPolicy;
use App\Service\CurriculumImport\OfficialTymmImportService;
use App\Service\CurriculumImport\OfficialTymmProgramYamlLoader;
use App\Service\SecurityAuditRecorder;
use App\Tigi\TigiSeedService;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * Lets a SuperAdmin run the committed one-time data imports from the admin panel instead of the
 * server console: TYMM-2026 official programs, interactive game/simulation packages, the Tigi
 * knowledge base and the MEB school list. Every import only adds missing rows (curriculum rows as
 * drafts), is safe to run twice, and asks for the current password before writing.
 */
final class AdminDataImports
{
    public const KINDS = ['tymm', 'catalog', 'interactive', 'tigi', 'schools', 'konular'];
    /** Kinds that write in batches and continue by themselves after one password confirmation. */
    public const BATCHED = ['tymm', 'catalog'];
    public const CATALOG_BATCH = 40;
    public const SCHOOL_LIST_FILE = 'data/schools/meb/okul-listesi.csv';
    /** Programs written per request; the panel continues automatically until none are left. */
    public const TYMM_BATCH = 20;

    public function __construct(
        private readonly OfficialTymmProgramYamlLoader $tymmLoader,
        private readonly OfficialTymmImportService $tymm,
        private readonly InteractiveImportService $interactive,
        private readonly TigiSeedService $tigi,
        private readonly AdminSchoolListService $schools,
        private readonly TymmCatalogImport $catalog,
        private readonly EnglishTopicRepair $englishTopics,
        private readonly ActiveVerifiedUserPolicy $activeUsers,
        private readonly UserPasswordHasherInterface $passwords,
        private readonly SecurityAuditRecorder $audit,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
        #[Autowire(service: 'limiter.admin_data_import_reauth')]
        private readonly RateLimiterFactory $reauthLimiter,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{programs: int, units: int, outcomes: int, existing: int, skipped: int, conflicts: int, subjects: int, plan: string}
     */
    public function tymmPreview(): array
    {
        [$documents, $paths] = $this->tymmDocuments();
        $plan = $this->tymm->plan($documents, $paths);
        $summary = ['programs' => 0, 'units' => 0, 'outcomes' => 0, 'existing' => 0, 'skipped' => 0, 'conflicts' => 0, 'subjects' => 0, 'plan' => $plan['plan']];
        foreach ($plan['rows'] as $row) {
            if ($row['subjectNew']) {
                ++$summary['subjects'];
            }
            switch ($row['state']) {
                case OfficialTymmImportService::STATE_NEW:
                    ++$summary['programs'];
                    $summary['units'] += \count($row['document']->themes);
                    $summary['outcomes'] += \count($row['document']->outcomes);
                    break;
                case OfficialTymmImportService::STATE_EXISTS:
                    ++$summary['existing'];
                    break;
                case OfficialTymmImportService::STATE_SKIPPED:
                    ++$summary['skipped'];
                    break;
                default:
                    ++$summary['conflicts'];
            }
        }

        return $summary;
    }

    /**
     * @return array{games: int, simulations: int, tasks: int, pending: int, skipped: int, unmatchedSubjects: list<string>}
     */
    public function interactivePreview(): array
    {
        $report = $this->interactive->run($this->interactive->defaultSource(), false, null);

        return [
            'games' => $report['games'],
            'simulations' => $report['simulations'],
            'tasks' => $report['tasks'],
            'pending' => max(0, $report['games'] + $report['simulations'] + $report['tasks'] - $report['skipped']),
            'skipped' => $report['skipped'],
            'unmatchedSubjects' => $report['unmatchedSubjects'],
        ];
    }

    /**
     * @return array<string, int>
     */
    public function tigiPreview(): array
    {
        return $this->tigi->run($this->tigi->defaultFile(), false, null);
    }

    /**
     * @return array{subjects: int, units: int, topics: int, existing: int, skipped: int}
     */
    public function catalogPreview(): array
    {
        return $this->catalog->preview($this->tymmDocuments()[0]);
    }

    /**
     * İngilizce konu düzeltmesi: kaç ünitede kaç konu arşivlenir / eklenir.
     *
     * @return array{units: int, archive: int, create: int, kept: int}
     */
    public function englishTopicsPreview(): array
    {
        return $this->englishTopics->preview($this->tymmDocuments()[0]);
    }

    /**
     * @return array{rows: int, provinces: int, districts: int, new: int, existing: int}
     */
    public function schoolsPreview(): array
    {
        $handle = fopen($this->schoolListPath(), 'r');
        if (false === $handle) {
            throw new \RuntimeException('School list file is missing.');
        }
        $existing = $this->schools->existingMebCodes();
        $summary = ['rows' => 0, 'provinces' => 0, 'districts' => 0, 'new' => 0, 'existing' => 0];
        $provinces = [];
        $districts = [];
        try {
            fgetcsv($handle, null, ',', '"', '');
            while (false !== ($row = fgetcsv($handle, null, ',', '"', ''))) {
                if (\count($row) < 6) {
                    continue;
                }
                ++$summary['rows'];
                $provinces[(string) $row[0]] = true;
                $districts[$row[0].'|'.$row[1]] = true;
                if (isset($existing[(string) $row[5]])) {
                    ++$summary['existing'];
                } else {
                    ++$summary['new'];
                }
            }
        } finally {
            fclose($handle);
        }
        $summary['provinces'] = \count($provinces);
        $summary['districts'] = \count($districts);

        return $summary;
    }

    /**
     * @return array{created: int, skipped: int, remaining: int}
     *
     * @throws AdminDataImportException
     */
    public function apply(User $actor, string $currentPassword, string $kind, string $expectedPlan = ''): array
    {
        if (!$this->activeUsers->isActiveVerifiedSuperAdmin($actor)) {
            throw new AdminDataImportException('Veri aktarımını yalnız Süper Yönetici çalıştırabilir.');
        }
        if (!$this->reauthLimiter->create('data-import-'.$actor->getId()->toRfc4122())->consume()->isAccepted()) {
            throw new AdminDataImportException('Çok fazla deneme yapıldı. 15 dakika sonra tekrar dene.');
        }
        if ('' === $currentPassword || !$this->passwords->isPasswordValid($actor, $currentPassword)) {
            throw new AdminDataImportException('Mevcut parolan doğrulanamadı.');
        }
        if (!\in_array($kind, self::KINDS, true)) {
            throw new AdminDataImportException('Bilinmeyen aktarım.');
        }

        try {
            $result = match ($kind) {
                'tymm' => $this->applyTymm($expectedPlan),
                'interactive' => $this->applyInteractive($actor),
                'schools' => $this->applySchools($actor),
                'catalog' => $this->catalog->apply($this->tymmDocuments()[0], self::CATALOG_BATCH),
                'konular' => $this->applyEnglishTopics(),
                default => $this->applyTigi($actor),
            };
        } catch (AdminDataImportException $exception) {
            throw $exception;
        } catch (CatalogException $exception) {
            throw new AdminDataImportException('Katalog aktarımı durdu: '.$exception->getMessage(), 0, $exception);
        } catch (CurriculumImportException $exception) {
            if (str_starts_with($exception->getMessage(), 'Plan değişti')) {
                throw new AdminDataImportException('Plan değişti: önizleme açıldıktan sonra müfredat verisi değişti. Sayfayı yenile, yeni önizlemeye bakıp tekrar dene.', 0, $exception);
            }
            throw new AdminDataImportException($exception->getMessage(), 0, $exception);
        } catch (\InvalidArgumentException|\RuntimeException $exception) {
            $this->logger->error('Admin data import failed.', ['kind' => $kind, 'exception' => $exception]);
            throw new AdminDataImportException('Aktarım tamamlanamadı. Ayrıntı sistem günlüğüne yazıldı; hiçbir kayıt yayınlanmadı.', 0, $exception);
        }

        $this->audit->record(new SecurityAuditContext(
            action: SecurityAuditAction::AdminDataImportApplied,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $actor,
            metadata: ['source' => $kind, 'created_count' => $result['created'], 'skipped_count' => $result['skipped']],
            captureRequestHashes: false,
        ));

        return $result + ['remaining' => 0];
    }

    /**
     * Next batch of an import the actor already confirmed with the password (the controller keeps that
     * short-lived confirmation in the session). Re-plans from the committed files; never asks again.
     *
     * @return array{created: int, skipped: int, remaining: int}
     *
     * @throws AdminDataImportException
     */
    public function continueBatch(User $actor, string $kind): array
    {
        if (!$this->activeUsers->isActiveVerifiedSuperAdmin($actor)) {
            throw new AdminDataImportException('Veri aktarımını yalnız Süper Yönetici çalıştırabilir.');
        }
        if (!\in_array($kind, self::BATCHED, true)) {
            throw new AdminDataImportException('Bilinmeyen aktarım.');
        }
        try {
            [$documents, $paths] = $this->tymmDocuments();
            if ('catalog' === $kind) {
                return $this->catalog->apply($documents, self::CATALOG_BATCH);
            }
            $plan = $this->tymm->plan($documents, $paths);

            return $this->applyTymm($plan['plan']);
        } catch (AdminDataImportException $exception) {
            throw $exception;
        } catch (CurriculumImportException|CatalogException $exception) {
            throw new AdminDataImportException($exception->getMessage(), 0, $exception);
        } catch (\InvalidArgumentException|\RuntimeException $exception) {
            $this->logger->error('Admin data import continuation failed.', ['exception' => $exception]);
            throw new AdminDataImportException('Aktarım tamamlanamadı. Ayrıntı sistem günlüğüne yazıldı.', 0, $exception);
        }
    }

    /**
     * @return array{created: int, skipped: int, remaining: int}
     */
    private function applyTymm(string $expectedPlan): array
    {
        if (1 !== preg_match('/^[a-f0-9]{64}$/', $expectedPlan)) {
            throw new AdminDataImportException('Önizleme bilgisi eksik; sayfayı yenileyip tekrar dene.');
        }
        [$documents, $paths] = $this->tymmDocuments();
        $result = $this->tymm->apply($documents, $paths, $expectedPlan, self::TYMM_BATCH);

        return ['created' => $result['counts']['program'], 'skipped' => 0, 'remaining' => $result['remaining']];
    }

    /**
     * @return array{created: int, skipped: int}
     */
    private function applyInteractive(User $actor): array
    {
        if ($this->tymmPreview()['programs'] > 0) {
            throw new AdminDataImportException('Önce 1. adımı (müfredat) tamamla; oyunlar derslere ancak müfredat eklendikten sonra bağlanır.');
        }
        $report = $this->interactive->run($this->interactive->defaultSource(), true, $actor);

        return ['created' => $report['created'], 'skipped' => $report['skipped']];
    }

    /**
     * @return array{created: int, skipped: int}
     */
    private function applyTigi(User $actor): array
    {
        $counts = $this->tigi->run($this->tigi->defaultFile(), true, $actor);

        return [
            'created' => $counts['answers_created'] + $counts['chips_created'] + $counts['settings_created'],
            'skipped' => $counts['answers_skipped'] + $counts['chips_skipped'] + $counts['settings_skipped'],
        ];
    }

    /**
     * @return array{created: int, skipped: int}
     */
    private function applySchools(User $actor): array
    {
        try {
            $result = $this->schools->import($actor, $this->schoolListPath(), 'okul-listesi.csv');
        } catch (SchoolListException $exception) {
            throw new AdminDataImportException($exception->getMessage(), 0, $exception);
        }
        if ([] !== $result['errors']) {
            $this->logger->warning('MEB school list rows skipped.', ['count' => \count($result['errors']), 'first' => \array_slice($result['errors'], 0, 5)]);
        }

        return ['created' => $result['inserted'], 'skipped' => $result['updated'] + \count($result['errors'])];
    }

    private function schoolListPath(): string
    {
        return $this->projectDir.'/'.self::SCHOOL_LIST_FILE;
    }

    /**
     * @return array{0: array<string, \App\Service\CurriculumImport\OfficialTymmProgramDocument>, 1: list<string>}
     */
    /**
     * @return array{created: int, skipped: int, remaining: int}
     */
    private function applyEnglishTopics(): array
    {
        $result = $this->englishTopics->apply($this->tymmDocuments()[0]);

        return ['created' => $result['create'], 'skipped' => $result['archive'], 'remaining' => 0];
    }

    /**
     * @return array{0: array<string, \App\Service\CurriculumImport\OfficialTymmProgramDocument>, 1: list<string>}
     */
    private function tymmDocuments(): array
    {
        $dir = $this->projectDir.'/'.OfficialTymmProgramYamlLoader::RELATIVE_DIR;
        $paths = glob($dir.'/*/grade-*.yaml') ?: [];

        return [$this->tymmLoader->loadDirectory($dir), $paths];
    }
}
