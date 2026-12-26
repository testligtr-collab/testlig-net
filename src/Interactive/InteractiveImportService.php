<?php

declare(strict_types=1);

namespace App\Interactive;

use App\Entity\LearningContent;
use App\Entity\Subject;
use App\Entity\User;
use App\Enum\GradeLevel;
use App\Enum\LearningContentScope;
use App\Enum\LearningContentSourceType;
use App\Enum\LearningContentType;
use App\Enum\SubjectStatus;
use App\Repository\LearningContentRevisionRepository;
use App\Repository\SubjectRepository;
use App\Service\LearningContentManager;
use App\Service\LearningContentTitleNormalizer;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Imports workshop packages as platform LearningContent drafts. Never publishes.
 */
final class InteractiveImportService
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
        private readonly InteractiveEngineCatalog $engines,
        private readonly SubjectRepository $subjects,
        private readonly LearningContentRevisionRepository $revisions,
        private readonly LearningContentManager $contents,
        private readonly LearningContentTitleNormalizer $titles,
        private readonly Connection $connection,
    ) {
    }

    public function defaultSource(): string
    {
        $workshop = $this->projectDir.\DIRECTORY_SEPARATOR.'.cursor'.\DIRECTORY_SEPARATOR.'oyun-sim';
        if (is_dir($workshop.\DIRECTORY_SEPARATOR.'icerik')) {
            return $workshop;
        }

        return $this->engines->defaultCatalogDir();
    }

    /**
     * @return array{
     *     games: int,
     *     simulations: int,
     *     tasks: int,
     *     created: int,
     *     skipped: int,
     *     unmatchedSubjects: list<string>
     * }
     */
    public function run(string $source, bool $apply, ?User $actor): array
    {
        $layout = $this->layout($source);
        $subjects = $this->subjectsByName();
        $unmatched = [];
        $created = 0;
        $skipped = 0;

        $games = $this->gamePackages($layout['games']);
        $tasks = $this->taskPackages($layout['tasks']);
        $simulations = $this->simulations($layout['simulations']);

        foreach ($games as $package) {
            $subject = $this->matchSubject($package['subject'], $subjects);
            if (!$subject instanceof Subject) {
                $unmatched[$package['subject']] = $package['subject'];
                ++$skipped;
                continue;
            }
            $result = $this->persist($apply, $actor, $subject, $package);
            $created += $result['created'];
            $skipped += $result['skipped'];
        }

        foreach ($simulations as $package) {
            $subject = $this->matchSubject($package['subject'], $subjects);
            if (!$subject instanceof Subject) {
                $unmatched[$package['subject']] = $package['subject'];
                ++$skipped;
                continue;
            }
            $result = $this->persist($apply, $actor, $subject, $package);
            $created += $result['created'];
            $skipped += $result['skipped'];
        }

        $simulationMeta = [];
        foreach ($simulations as $package) {
            $simulationMeta[$package['slug']] = $package;
        }
        foreach ($tasks as $package) {
            $meta = $simulationMeta[$package['simulation']] ?? null;
            $subjectLabel = \is_array($meta) ? $meta['subject'] : '';
            $subject = $this->matchSubject($subjectLabel, $subjects);
            if (!$subject instanceof Subject) {
                $label = '' !== $subjectLabel ? $subjectLabel : $package['simulation'];
                $unmatched[$label] = $label;
                ++$skipped;
                continue;
            }
            $package['subject'] = $subjectLabel;
            $result = $this->persist($apply, $actor, $subject, $package);
            $created += $result['created'];
            $skipped += $result['skipped'];
        }

        $unmatchedSubjects = array_values($unmatched);
        sort($unmatchedSubjects);

        return [
            'games' => \count($games),
            'simulations' => \count($simulations),
            'tasks' => \count($tasks),
            'created' => $created,
            'skipped' => $skipped,
            'unmatchedSubjects' => $unmatchedSubjects,
        ];
    }

    /**
     * @return array{games: string, tasks: string, simulations: string}
     */
    private function layout(string $source): array
    {
        $source = $this->absolute($source);
        if (is_dir($source.\DIRECTORY_SEPARATOR.'icerik')) {
            $simulations = is_dir($source.\DIRECTORY_SEPARATOR.'simulasyonlar')
                ? $source.\DIRECTORY_SEPARATOR.'simulasyonlar'
                : $this->engines->enginesDir().\DIRECTORY_SEPARATOR.'sim';

            return [
                'games' => $source.\DIRECTORY_SEPARATOR.'icerik',
                'tasks' => $source.\DIRECTORY_SEPARATOR.'icerik'.\DIRECTORY_SEPARATOR.'simgorev',
                'simulations' => $simulations,
            ];
        }

        throw new \InvalidArgumentException('Interactive import source is missing icerik/.');
    }

    private function absolute(string $source): string
    {
        if ('' === $source) {
            $source = $this->defaultSource();
        }
        if (!str_starts_with($source, '/') && !preg_match('/^[A-Za-z]:[\\\\\\/]/', $source)) {
            $source = $this->projectDir.\DIRECTORY_SEPARATOR.str_replace(['/', '\\'], \DIRECTORY_SEPARATOR, $source);
        }
        $real = realpath($source);
        if (!\is_string($real) || !is_dir($real)) {
            throw new \InvalidArgumentException('Interactive import source was not found.');
        }

        return $real;
    }

    /**
     * @return list<array{key: string, code: string, title: string, grade: GradeLevel, subject: string, type: LearningContentType, document: array<string, mixed>, slug: string}>
     */
    private function gamePackages(string $dir): array
    {
        $packages = [];
        foreach (glob($dir.\DIRECTORY_SEPARATOR.'sinif-*'.\DIRECTORY_SEPARATOR.'*.json') ?: [] as $file) {
            $grade = $this->gradeFromPath($file);
            $payload = $this->readJson($file);
            $template = $payload['sablon'] ?? null;
            $data = $payload['veri'] ?? null;
            if (!\is_string($template) || !\is_array($data) || array_is_list($data) || !$grade instanceof GradeLevel) {
                throw new \InvalidArgumentException('Invalid game package: '.basename($file));
            }
            $slug = basename($file, '.json');
            $title = \is_string($data['title'] ?? null) ? $data['title'] : $slug;
            $subject = \is_string($data['subject'] ?? null) ? $data['subject'] : '';
            $key = 'game:sinif-'.$grade->value.':'.$slug;
            $packages[] = [
                'key' => $key,
                'code' => $this->codeFor($key),
                'title' => $title,
                'grade' => $grade,
                'subject' => $subject,
                'type' => LearningContentType::EducationalGame,
                'document' => ['engine' => 'game:'.$template, 'data' => $data],
                'slug' => $slug,
            ];
        }
        usort($packages, static fn (array $a, array $b): int => $a['key'] <=> $b['key']);

        return $packages;
    }

    /**
     * @return list<array{key: string, code: string, title: string, grade: GradeLevel, subject: string, type: LearningContentType, document: array<string, mixed>, slug: string, simulation: string}>
     */
    private function taskPackages(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $packages = [];
        foreach (glob($dir.\DIRECTORY_SEPARATOR.'sinif-*'.\DIRECTORY_SEPARATOR.'*.json') ?: [] as $file) {
            $grade = $this->gradeFromPath($file);
            $payload = $this->readJson($file);
            $simulation = $payload['simulasyon'] ?? null;
            $task = $payload['gorev'] ?? null;
            if (!\is_string($simulation) || !\is_array($task) || array_is_list($task) || !$grade instanceof GradeLevel) {
                throw new \InvalidArgumentException('Invalid simulation task: '.basename($file));
            }
            $taskKey = \is_string($task['key'] ?? null) ? $task['key'] : basename($file, '.json');
            $task['g'] = $grade->value;
            $title = \is_string($task['title'] ?? null) ? $task['title'] : $taskKey;
            $key = 'task:'.$taskKey;
            $packages[] = [
                'key' => $key,
                'code' => $this->codeFor($key),
                'title' => $title,
                'grade' => $grade,
                'subject' => '',
                'type' => LearningContentType::Simulation,
                'document' => ['engine' => 'sim:'.$simulation, 'task' => $task],
                'slug' => $taskKey,
                'simulation' => $simulation,
            ];
        }
        usort($packages, static fn (array $a, array $b): int => $a['key'] <=> $b['key']);

        return $packages;
    }

    /**
     * @return list<array{key: string, code: string, title: string, grade: GradeLevel, subject: string, type: LearningContentType, document: array<string, mixed>, slug: string}>
     */
    private function simulations(string $dir): array
    {
        $packages = [];
        $workshopFiles = is_dir($dir.\DIRECTORY_SEPARATOR.'kesir-pizza')
            ? glob($dir.\DIRECTORY_SEPARATOR.'*'.\DIRECTORY_SEPARATOR.'index.html')
            : glob($dir.\DIRECTORY_SEPARATOR.'*.html');
        $files = \is_array($workshopFiles) ? $workshopFiles : [];
        foreach ($files as $file) {
            $slug = str_ends_with($file, 'index.html') ? basename(\dirname($file)) : basename($file, '.html');
            $html = file_get_contents($file);
            if (!\is_string($html)) {
                continue;
            }
            $title = $slug;
            if (1 === preg_match('/<h1>(.*?)<\/h1>/s', $html, $heading)) {
                $title = trim(html_entity_decode(strip_tags($heading[1]), \ENT_QUOTES | \ENT_HTML5, 'UTF-8'));
            }
            $grade = GradeLevel::Grade1;
            $subject = '';
            if (1 === preg_match('/<p class="sub">\s*(\d+)[^·]*·\s*([^—<]+)/u', $html, $meta)) {
                $grade = GradeLevel::tryFrom((int) $meta[1]) ?? GradeLevel::Grade1;
                $subject = trim($meta[2]);
            }
            $key = 'sim:'.$slug;
            $packages[] = [
                'key' => $key,
                'code' => $this->codeFor($key),
                'title' => '' !== $title ? $title : $slug,
                'grade' => $grade,
                'subject' => $subject,
                'type' => LearningContentType::Simulation,
                'document' => ['engine' => 'sim:'.$slug, 'task' => null],
                'slug' => $slug,
            ];
        }
        usort($packages, static fn (array $a, array $b): int => $a['key'] <=> $b['key']);

        return $packages;
    }

    /**
     * @param array{key: string, code: string, title: string, grade: GradeLevel, subject: string, type: LearningContentType, document: array<string, mixed>} $package
     *
     * @return array{created: int, skipped: int}
     */
    private function persist(bool $apply, ?User $actor, Subject $subject, array $package): array
    {
        $existing = $this->revisions->findPlatformContentBySourceReference($package['key']);
        if ($existing instanceof LearningContent) {
            return ['created' => 0, 'skipped' => 1];
        }
        if (!$apply) {
            return ['created' => 0, 'skipped' => 0];
        }
        if (!$actor instanceof User) {
            throw new \InvalidArgumentException('Apply requires an active verified SuperAdmin actor.');
        }
        $this->contents->createDraft(
            $actor,
            LearningContentScope::Platform,
            null,
            $subject,
            $package['grade'],
            $package['type'],
            $package['code'],
            $this->availableTitle($package['title'], $package['grade']->value, $package['code']),
            null,
            $package['document'],
            [],
            'interactive_import',
            sourceType: LearningContentSourceType::Imported,
            sourceReference: $package['key'],
        );

        return ['created' => 1, 'skipped' => 0];
    }

    /**
     * @return array<string, Subject>
     */
    private function subjectsByName(): array
    {
        $map = [];
        foreach ($this->subjects->findActiveOrdered() as $subject) {
            if (SubjectStatus::Active !== $subject->getStatus()) {
                continue;
            }
            $map[$this->normalizeName($subject->getName())] = $subject;
        }

        return $map;
    }

    /**
     * @param array<string, Subject> $subjects
     */
    private function matchSubject(string $label, array $subjects): ?Subject
    {
        $normalized = $this->normalizeName($label);
        if (isset($subjects[$normalized])) {
            return $subjects[$normalized];
        }
        foreach (preg_split('/\s*[·\/]\s*/u', $label) ?: [] as $part) {
            $candidate = $this->normalizeName($part);
            if ('' !== $candidate && isset($subjects[$candidate])) {
                return $subjects[$candidate];
            }
        }

        return null;
    }

    private function normalizeName(string $name): string
    {
        return mb_strtolower(trim($name), 'UTF-8');
    }

    private function gradeFromPath(string $file): ?GradeLevel
    {
        if (1 !== preg_match('/sinif-(\d+)/', $file, $match)) {
            return null;
        }

        return GradeLevel::tryFrom((int) $match[1]);
    }

    /**
     * @return array<string, mixed>
     */
    private function readJson(string $file): array
    {
        $raw = file_get_contents($file);
        if (!\is_string($raw)) {
            throw new \InvalidArgumentException('Package could not be read.');
        }
        $decoded = json_decode($raw, true, 512, \JSON_THROW_ON_ERROR);
        if (!\is_array($decoded) || array_is_list($decoded)) {
            throw new \InvalidArgumentException('Package JSON must be an object.');
        }
        $object = [];
        foreach ($decoded as $key => $value) {
            if (!\is_string($key)) {
                throw new \InvalidArgumentException('Package JSON must be an object.');
            }
            $object[$key] = $value;
        }

        return $object;
    }

    /**
     * Platform content slugs come from the title and must be unique; packages often share a title
     * across grades ("Saat"), so a taken title gets the grade, then the package code, appended.
     */
    private function availableTitle(string $title, int $grade, string $code): string
    {
        foreach ([$title, $title.' ('.$grade.'. sınıf)', $title.' ('.$grade.'. sınıf, '.substr($code, 2, 6).')'] as $candidate) {
            $slug = $this->titles->normalize($candidate)['slug'];
            $taken = $this->connection->fetchOne("SELECT 1 FROM learning_contents WHERE scope = 'platform' AND slug = ?", [$slug]);
            if (false === $taken) {
                return $candidate;
            }
        }

        throw new \RuntimeException('No free title for interactive package '.$code.'.');
    }

    private function codeFor(string $key): string
    {
        return 'ig'.substr(hash('sha256', $key), 0, 20);
    }
}
