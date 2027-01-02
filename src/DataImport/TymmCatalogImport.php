<?php

declare(strict_types=1);

namespace App\DataImport;

use App\Entity\CatalogSubject;
use App\Entity\CatalogTopic;
use App\Enum\GradeLevel;
use App\Exception\CatalogException;
use App\Repository\CatalogSubjectRepository;
use App\Service\CatalogImport\CatalogImportDocument;
use App\Service\CatalogImport\CatalogImportService;
use App\Service\CatalogImport\CatalogImportTopicNode;
use App\Service\CatalogImport\CatalogImportUnitNode;
use App\Service\CatalogPublish\CatalogPublishTreeService;
use App\Service\CatalogSlugger;
use App\Service\CurriculumImport\OfficialTymmProgramDocument;

/**
 * Builds the student catalog (ders → ünite → konu) from the committed TYMM program files and publishes
 * it, so the courses are visible to students right away (lise stays behind the high_school flag).
 *
 * One catalog subject per program (grade + course); its source identity is the program code, so a
 * second run skips what already exists and never touches a subject an admin made or edited by hand.
 * Units are the TYMM themes; topics are the theme's "İçerik Çerçevesi" lines (or the theme title);
 * for English the theme's sub-themes (see topicTitles()).
 */
final class TymmCatalogImport
{
    public const SOURCE_VERSION = 'TYMM-2026';
    public const SOURCE_URL = 'https://tymm.meb.gov.tr';

    /** Core courses first in the catalog; everything else follows in file order. */
    private const ORDER = [
        'turkce', 'turk_dili_edebiyati', 'matematik', 'hayat_bilgisi', 'fen_bilimleri', 'fizik', 'kimya', 'biyoloji',
        'sosyal_bilgiler', 'tarih', 'inkilap_tarihi', 'cografya', 'felsefe', 'ingilizce', 'din_kulturu',
        'gorsel_sanatlar', 'muzik', 'beden_egitimi_oyun', 'beden_egitimi_spor', 'bilisim_teknolojileri', 'teknoloji_tasarim',
        'insan_haklari', 'trafik_guvenligi',
    ];

    public function __construct(
        private readonly CatalogImportService $catalogImport,
        private readonly CatalogPublishTreeService $publishTree,
        private readonly CatalogSubjectRepository $subjects,
        private readonly CatalogSlugger $slugger,
    ) {
    }

    /**
     * @param array<string, OfficialTymmProgramDocument> $programs
     *
     * @return array{subjects: int, units: int, topics: int, existing: int, skipped: int}
     */
    public function preview(array $programs): array
    {
        $summary = ['subjects' => 0, 'units' => 0, 'topics' => 0, 'existing' => 0, 'skipped' => 0];
        foreach ($programs as $program) {
            $document = $this->document($program);
            $state = $this->state($document);
            if ('new' === $state) {
                ++$summary['subjects'];
                $summary['units'] += \count($document->units);
                $summary['topics'] += $document->topicCount();
            } elseif ('exists' === $state) {
                ++$summary['existing'];
            } else {
                ++$summary['skipped'];
            }
        }

        return $summary;
    }

    /**
     * Imports and publishes at most $limit new subjects (each in its own transaction).
     *
     * @param array<string, OfficialTymmProgramDocument> $programs
     *
     * @return array{created: int, skipped: int, remaining: int}
     */
    public function apply(array $programs, int $limit): array
    {
        $created = 0;
        $remaining = 0;
        foreach ($programs as $program) {
            $document = $this->document($program);
            if ('new' !== $this->state($document)) {
                continue;
            }
            if ($created >= $limit) {
                ++$remaining;
                continue;
            }
            $this->catalogImport->importDocument($document, true, false);
            $this->publishTree->publish(
                self::SOURCE_VERSION,
                $document->subjectSourceCode,
                1,
                \count($document->units),
                $document->topicCount(),
                true,
                $document->gradeLevel,
            );
            ++$created;
        }

        return ['created' => $created, 'skipped' => 0, 'remaining' => $remaining];
    }

    /**
     * new: will be created · exists: already imported from this program · taken: the grade already has
     * a course with the same name (made by hand or by an older fixture), left alone.
     */
    private function state(CatalogImportDocument $document): string
    {
        if ($this->subjects->findOneBySourceIdentity(self::SOURCE_VERSION, $document->subjectSourceCode, 1) instanceof CatalogSubject) {
            return 'exists';
        }
        if ($this->subjects->existsSlugForGrade($document->gradeLevel, $this->slugger->slugify($document->subjectName))) {
            return 'taken';
        }

        return 'new';
    }

    private function document(OfficialTymmProgramDocument $program): CatalogImportDocument
    {
        // The unit/topic node classes live in CatalogImportDocument.php.
        class_exists(CatalogImportDocument::class);
        $units = [];
        $unitSlugs = [];
        foreach ($program->themes as $theme) {
            $title = null !== $this->slug($theme['title']) ? $theme['title'] : $theme['themeNumber'].'. Tema';
            $name = $this->uniqueName($title, $unitSlugs, 160);
            $topics = [];
            $topicSlugs = [];
            $titles = self::topicTitles($program->subjectCode, $theme['contentFramework'], $name);
            foreach ($titles as $title) {
                if (mb_strlen($title) < 2 || mb_strlen($title) > 180 || null === $this->slug($title)) {
                    continue;
                }
                $topicName = $this->uniqueName($title, $topicSlugs, 180);
                $topics[] = new CatalogImportTopicNode($topicName, \count($topics) + 1, 'tymm-'.$theme['tymmUnitId'].'-k'.(\count($topics) + 1));
            }
            if ([] === $topics) {
                $topics[] = new CatalogImportTopicNode($name, 1, 'tymm-'.$theme['tymmUnitId'].'-k1');
            }
            $units[] = new CatalogImportUnitNode($name, 'tymm-'.$theme['tymmUnitId'], 1, \count($units) + 1, $topics);
        }
        $position = array_search($program->subjectCode, self::ORDER, true);

        return new CatalogImportDocument(
            'tymm',
            self::SOURCE_VERSION,
            self::SOURCE_URL,
            self::SOURCE_URL,
            $program->subjectName,
            GradeLevel::from($program->gradeLevel),
            false === $position ? 100 : $position + 1,
            $program->programCode,
            $units,
        );
    }

    /**
     * Konu başlıkları. İngilizce programlarında İçerik Çerçevesi satırları konu değil (kelime listeleri,
     * dil bilgisi örnekleri, “Target … in Use” başlıkları); konu olarak temanın alt temaları alınır (31.12.2026).
     *
     * @param list<string> $contentFramework
     *
     * @return list<string>
     */
    public static function topicTitles(string $subjectCode, array $contentFramework, string $themeName): array
    {
        if (!str_contains($subjectCode, 'ingilizce')) {
            return [] !== $contentFramework ? $contentFramework : [$themeName];
        }
        $subThemes = self::englishSubThemes($contentFramework);

        return [] !== $subThemes ? $subThemes : [$themeName];
    }

    /**
     * “Sub-Themes: A; b; c.” satırından ["A", "B", "C"].
     *
     * @param list<string> $contentFramework
     *
     * @return list<string>
     */
    public static function englishSubThemes(array $contentFramework): array
    {
        foreach ($contentFramework as $line) {
            if (1 !== preg_match('/^\s*sub-?themes?\s*:\s*(.+)$/iu', $line, $match)) {
                continue;
            }
            $titles = [];
            foreach (explode(';', $match[1]) as $part) {
                $part = trim(rtrim(trim($part), '.'));
                if ('' === $part) {
                    continue;
                }
                $title = mb_strtoupper(mb_substr($part, 0, 1)).mb_substr($part, 1);
                if (!\in_array($title, $titles, true)) {
                    $titles[] = $title;
                }
            }

            return $titles;
        }

        return [];
    }

    /**
     * @param array<string, true> $seen slugs already used in the same parent
     */
    private function uniqueName(string $name, array &$seen, int $max): string
    {
        $name = trim($name);
        if (mb_strlen($name) > $max) {
            $name = rtrim(mb_substr($name, 0, $max - 1)).'…';
        }
        $candidate = $name;
        for ($n = 2; isset($seen[(string) $this->slug($candidate)]); ++$n) {
            $suffix = ' ('.$n.')';
            $candidate = rtrim(mb_substr($name, 0, $max - mb_strlen($suffix))).$suffix;
        }
        $seen[(string) $this->slug($candidate)] = true;

        return $candidate;
    }

    private function slug(string $value): ?string
    {
        try {
            return $this->slugger->slugify($value, CatalogTopic::SLUG_MAX);
        } catch (CatalogException) {
            return null;
        }
    }
}
