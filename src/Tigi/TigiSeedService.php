<?php

declare(strict_types=1);

namespace App\Tigi;

use App\Entity\TigiAnswer;
use App\Entity\TigiChip;
use App\Entity\TigiSetting;
use App\Entity\User;
use App\Enum\TigiChannel;
use App\Enum\TigiSection;
use App\Repository\TigiAnswerRepository;
use App\Repository\TigiChipRepository;
use App\Repository\TigiSettingRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Loads the committed Tigi knowledge base. Existing source ids are left untouched.
 */
final class TigiSeedService
{
    public const DEFAULT_FILE = 'data/tigi/bilgi-tabani-tam.json';

    private const LOCK_NAME = 'app.tigi.seed';

    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
        private readonly EntityManagerInterface $em,
        private readonly TigiAnswerRepository $answers,
        private readonly TigiChipRepository $chips,
        private readonly TigiSettingRepository $settings,
        private readonly TigiRouteAllowlist $routes,
    ) {
    }

    public function defaultFile(): string
    {
        return $this->projectDir.\DIRECTORY_SEPARATOR.str_replace('/', \DIRECTORY_SEPARATOR, self::DEFAULT_FILE);
    }

    /**
     * @return array{
     *     answers_created: int,
     *     answers_skipped: int,
     *     chips_created: int,
     *     chips_skipped: int,
     *     settings_created: int,
     *     settings_skipped: int,
     *     needs_review: int
     * }
     */
    public function run(string $path, bool $apply, ?User $actor): array
    {
        $plan = $this->plan($path);
        if (!$apply) {
            return $plan['counts'];
        }
        if (!$actor instanceof User) {
            throw new \InvalidArgumentException('Apply requires an actor.');
        }

        $connection = $this->em->getConnection();
        $locked = (int) $connection->fetchOne('SELECT GET_LOCK(?, 10)', [self::LOCK_NAME]);
        if (1 !== $locked) {
            throw new \RuntimeException('Tigi seed lock could not be acquired.');
        }

        try {
            $this->em->beginTransaction();
            try {
                $now = new \DateTimeImmutable('now');
                $counts = [
                    'answers_created' => 0,
                    'answers_skipped' => 0,
                    'chips_created' => 0,
                    'chips_skipped' => 0,
                    'settings_created' => 0,
                    'settings_skipped' => 0,
                    'needs_review' => $plan['counts']['needs_review'],
                ];

                if (null === $this->settings->findCurrent()) {
                    $this->em->persist(TigiSetting::create(
                        $this->defaultEnabled(),
                        $plan['texts']['karsilama'],
                        $plan['texts']['bilinmeyen'],
                        $plan['texts']['konu_disi'],
                        $plan['texts']['kisisel_bilgi_uyarisi'],
                        $actor,
                        $now,
                    ));
                    ++$counts['settings_created'];
                } else {
                    ++$counts['settings_skipped'];
                }

                foreach ($plan['answers'] as $row) {
                    if (null !== $this->answers->findOneBySourceId($row['source_id'])) {
                        ++$counts['answers_skipped'];
                        continue;
                    }
                    $this->em->persist(TigiAnswer::create(
                        $row['source_id'],
                        $row['section'],
                        $row['channel'],
                        $row['question'],
                        $row['keywords'],
                        $row['answer'],
                        $row['buttons'],
                        $row['position'],
                        $row['needs_review'],
                        $actor,
                        $now,
                    ));
                    ++$counts['answers_created'];
                }

                foreach ($plan['chips'] as $row) {
                    if (null !== $this->chips->findOneBySectionAndLabel($row['section'], $row['label'])) {
                        ++$counts['chips_skipped'];
                        continue;
                    }
                    $this->em->persist(TigiChip::create($row['section'], $row['label'], $row['position'], $now));
                    ++$counts['chips_created'];
                }

                $this->em->flush();
                $this->em->commit();

                return $counts;
            } catch (\Throwable $exception) {
                $this->em->rollback();
                $this->em->clear();

                throw $exception;
            }
        } finally {
            $connection->executeStatement('SELECT RELEASE_LOCK(?)', [self::LOCK_NAME]);
        }
    }

    /**
     * @return array{
     *     counts: array{
     *         answers_created: int,
     *         answers_skipped: int,
     *         chips_created: int,
     *         chips_skipped: int,
     *         settings_created: int,
     *         settings_skipped: int,
     *         needs_review: int
     *     },
     *     texts: array{karsilama: string, bilinmeyen: string, konu_disi: string, kisisel_bilgi_uyarisi: string},
     *     answers: list<array{
     *         source_id: string,
     *         section: TigiSection,
     *         channel: TigiChannel,
     *         question: string,
     *         keywords: list<string>,
     *         answer: string,
     *         buttons: list<array{etiket: string, route: string}>,
     *         position: int,
     *         needs_review: bool
     *     }>,
     *     chips: list<array{section: TigiSection, label: string, position: int}>
     * }
     */
    public function plan(string $path): array
    {
        $missing = $this->routes->missingFromRouter();
        if ([] !== $missing) {
            throw new \RuntimeException('Tigi route allowlist is missing routes: '.implode(', ', $missing));
        }

        $payload = $this->read($path);
        $texts = $this->texts($payload);
        $answers = [];
        $chips = [];
        $needsReview = 0;
        $seenIds = [];

        foreach ($this->sections($payload) as $section => $block) {
            $sectionEnum = TigiSection::from($section);
            $position = 1;
            foreach ($block['yanitlar'] as $row) {
                $parsed = $this->answer($sectionEnum, $row, $position);
                if (isset($seenIds[$parsed['source_id']])) {
                    throw new \InvalidArgumentException('Duplicate Tigi source id: '.$parsed['source_id']);
                }
                $seenIds[$parsed['source_id']] = true;
                if ($parsed['needs_review']) {
                    ++$needsReview;
                }
                $answers[] = $parsed;
                ++$position;
            }
            $chipPosition = 1;
            foreach ($block['cipler'] as $chip) {
                if (!\is_string($chip)) {
                    throw new \InvalidArgumentException('Tigi chip must be a string.');
                }
                $chips[] = [
                    'section' => $sectionEnum,
                    'label' => $chip,
                    'position' => $chipPosition,
                ];
                ++$chipPosition;
            }
        }

        $counts = [
            'answers_created' => 0,
            'answers_skipped' => 0,
            'chips_created' => 0,
            'chips_skipped' => 0,
            'settings_created' => 0,
            'settings_skipped' => 0,
            'needs_review' => $needsReview,
        ];
        foreach ($answers as $row) {
            if (null === $this->answers->findOneBySourceId($row['source_id'])) {
                ++$counts['answers_created'];
            } else {
                ++$counts['answers_skipped'];
            }
        }
        foreach ($chips as $row) {
            if (null === $this->chips->findOneBySectionAndLabel($row['section'], $row['label'])) {
                ++$counts['chips_created'];
            } else {
                ++$counts['chips_skipped'];
            }
        }
        if (null === $this->settings->findCurrent()) {
            $counts['settings_created'] = 1;
        } else {
            $counts['settings_skipped'] = 1;
        }

        return [
            'counts' => $counts,
            'texts' => $texts,
            'answers' => $answers,
            'chips' => $chips,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function read(string $path): array
    {
        if (!is_file($path)) {
            throw new \InvalidArgumentException('Tigi seed file was not found.');
        }
        $decoded = json_decode((string) file_get_contents($path), true, 512, \JSON_THROW_ON_ERROR);
        if (!\is_array($decoded)) {
            throw new \InvalidArgumentException('Tigi seed file is invalid.');
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array{karsilama: string, bilinmeyen: string, konu_disi: string, kisisel_bilgi_uyarisi: string}
     */
    private function texts(array $payload): array
    {
        $texts = $payload['metinler'] ?? null;
        if (!\is_array($texts)) {
            throw new \InvalidArgumentException('Tigi seed texts are missing.');
        }
        $out = [];
        foreach (['karsilama', 'bilinmeyen', 'konu_disi', 'kisisel_bilgi_uyarisi'] as $key) {
            $value = $texts[$key] ?? null;
            if (!\is_string($value) || '' === trim($value)) {
                throw new \InvalidArgumentException('Tigi seed text is missing: '.$key);
            }
            $out[$key] = $value;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, array{cipler: list<mixed>, yanitlar: list<mixed>}>
     */
    private function sections(array $payload): array
    {
        $genel = $payload['genel'] ?? null;
        $roller = $payload['roller'] ?? null;
        if (!\is_array($genel) || !\is_array($roller)) {
            throw new \InvalidArgumentException('Tigi seed sections are missing.');
        }
        $sections = ['genel' => $this->block($genel)];
        foreach (TigiSection::cases() as $section) {
            if (TigiSection::Genel === $section) {
                continue;
            }
            $block = $roller[$section->value] ?? null;
            if (!\is_array($block)) {
                throw new \InvalidArgumentException('Tigi seed role section is missing: '.$section->value);
            }
            $sections[$section->value] = $this->block($block);
        }

        return $sections;
    }

    /**
     * @param array<mixed> $block
     *
     * @return array{cipler: list<mixed>, yanitlar: list<mixed>}
     */
    private function block(array $block): array
    {
        $chips = $block['cipler'] ?? null;
        $answers = $block['yanitlar'] ?? null;
        if (!\is_array($chips) || !\is_array($answers) || [] === $answers) {
            throw new \InvalidArgumentException('Tigi seed section is invalid.');
        }

        return [
            'cipler' => array_values($chips),
            'yanitlar' => array_values($answers),
        ];
    }

    /**
     * @return array{
     *     source_id: string,
     *     section: TigiSection,
     *     channel: TigiChannel,
     *     question: string,
     *     keywords: list<string>,
     *     answer: string,
     *     buttons: list<array{etiket: string, route: string}>,
     *     position: int,
     *     needs_review: bool
     * }
     */
    private function answer(TigiSection $section, mixed $row, int $position): array
    {
        if (!\is_array($row)) {
            throw new \InvalidArgumentException('Tigi seed answer is invalid.');
        }
        $sourceId = $row['id'] ?? null;
        $question = $row['soru'] ?? null;
        $keywords = $row['anahtar'] ?? null;
        $answer = $row['yanit'] ?? null;
        $channel = $row['kanal'] ?? null;
        $buttons = $row['dugmeler'] ?? [];
        if (!\is_string($sourceId) || !\is_string($question) || !\is_array($keywords) || !\is_string($answer) || !\is_string($channel) || !\is_array($buttons)) {
            throw new \InvalidArgumentException('Tigi seed answer fields are invalid.');
        }
        $keywordList = [];
        foreach ($keywords as $keyword) {
            if (!\is_string($keyword)) {
                throw new \InvalidArgumentException('Tigi seed keyword is invalid.');
            }
            $keywordList[] = $keyword;
        }
        $buttonList = [];
        foreach ($buttons as $button) {
            if (!\is_array($button) || !isset($button['etiket'], $button['route']) || !\is_string($button['etiket']) || !\is_string($button['route'])) {
                throw new \InvalidArgumentException('Tigi seed button is invalid.');
            }
            if (!$this->routes->allows($button['route'])) {
                throw new \InvalidArgumentException('Tigi seed route is not allowed: '.$button['route']);
            }
            $buttonList[] = ['etiket' => $button['etiket'], 'route' => $button['route']];
        }

        return [
            'source_id' => $sourceId,
            'section' => $section,
            'channel' => TigiChannel::from($channel),
            'question' => $question,
            'keywords' => $keywordList,
            'answer' => $answer,
            'buttons' => $buttonList,
            'position' => $position,
            'needs_review' => true === ($row['kontrol'] ?? false),
        ];
    }

    private function defaultEnabled(): bool
    {
        return \in_array($this->environment, ['dev', 'test'], true);
    }
}
