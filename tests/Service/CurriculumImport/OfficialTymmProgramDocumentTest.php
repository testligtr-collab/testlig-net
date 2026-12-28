<?php

declare(strict_types=1);

namespace App\Tests\Service\CurriculumImport;

use App\Exception\CurriculumImportException;
use App\Service\CurriculumImport\OfficialCurriculumReconcileYamlLoader;
use App\Service\CurriculumImport\OfficialTymmProgramDocument;
use App\Service\CurriculumImport\OfficialTymmProgramYamlLoader;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class OfficialTymmProgramDocumentTest extends TestCase
{
    public function testAllProgramFilesLoad(): void
    {
        $documents = (new OfficialTymmProgramYamlLoader())->loadDirectory($this->dir());
        self::assertCount(337, $documents);

        $outcomes = 0;
        $themes = 0;
        $links = 0;
        foreach ($documents as $document) {
            $outcomes += \count($document->outcomes);
            $themes += \count($document->themes);
            $links += $document->linkCount();
        }
        self::assertSame(8189, $outcomes);
        self::assertSame(1482, $themes);
        self::assertSame(9007, $links);

        // 1–12: high-school programs load too; Türk Dili ve Edebiyatı numbers outcomes without the grade.
        self::assertSame(9, $documents['fizik/grade-9.yaml']->gradeLevel);
        self::assertSame(12, $documents['turk_dili_edebiyati/grade-12.yaml']->gradeLevel);
        self::assertSame('TDE.1.1', $documents['turk_dili_edebiyati/grade-12.yaml']->outcomes[0]['officialCode']);
    }

    public function testGradeOneMathematicsMatchesTheVerifiedFixture(): void
    {
        $verified = (new OfficialCurriculumReconcileYamlLoader())->loadFile(
            \dirname(__DIR__, 3).'/data/curriculum/meb/tymm-2026/grade-1-matematik.yaml',
        );
        $expected = [];
        foreach ($verified->outcomes() as $outcome) {
            $expected[$outcome['officialCode']] = $outcome['description'];
        }

        $document = (new OfficialTymmProgramYamlLoader())->loadFile($this->dir().'/matematik/grade-1.yaml');
        $actual = [];
        foreach ($document->outcomes as $outcome) {
            $actual[$outcome['officialCode']] = $outcome['description'];
        }
        ksort($expected);
        ksort($actual);
        self::assertSame($expected, $actual);
        self::assertSame('mat_grade1_tymm', $document->programCode);
        self::assertCount(7, $document->themes);
    }

    public function testTurkishOutcomeIsStoredOnceButLinkedToSeveralThemes(): void
    {
        $document = (new OfficialTymmProgramYamlLoader())->loadFile($this->dir().'/turkce/grade-5.yaml');
        $themesWithReading = 0;
        foreach ($document->themes as $theme) {
            foreach ($theme['outcomes'] as $link) {
                if ('T.O.5.6' === $link['officialCode']) {
                    ++$themesWithReading;
                }
            }
        }
        self::assertGreaterThan(1, $themesWithReading);
        $codes = array_column($document->outcomes, 'officialCode');
        self::assertSame($codes, array_values(array_unique($codes)));
    }

    public function testDuplicateOutcomeIsRejected(): void
    {
        $raw = $this->raw('fen_bilimleri/grade-5.yaml');
        $raw['outcomes'][1]['official_code'] = $raw['outcomes'][0]['official_code'];
        $this->expectException(CurriculumImportException::class);
        OfficialTymmProgramDocument::fromArray($raw);
    }

    public function testUnknownThemeLinkIsRejected(): void
    {
        $raw = $this->raw('fen_bilimleri/grade-5.yaml');
        $raw['themes'][0]['outcomes'][0]['official_code'] = 'FB.5.9.9';
        $this->expectException(CurriculumImportException::class);
        OfficialTymmProgramDocument::fromArray($raw);
    }

    public function testCountMismatchIsRejected(): void
    {
        $raw = $this->raw('fen_bilimleri/grade-5.yaml');
        ++$raw['expected_outcome_count'];
        $this->expectException(CurriculumImportException::class);
        OfficialTymmProgramDocument::fromArray($raw);
    }

    public function testOutcomeFromAnotherGradeIsRejected(): void
    {
        $raw = $this->raw('fen_bilimleri/grade-5.yaml');
        $raw['program']['grade_level'] = 6;
        $this->expectException(CurriculumImportException::class);
        OfficialTymmProgramDocument::fromArray($raw);
    }

    public function testOrphanOutcomeIsRejected(): void
    {
        $raw = $this->raw('fen_bilimleri/grade-5.yaml');
        $orphan = array_shift($raw['themes'][0]['outcomes']);
        self::assertIsArray($orphan);
        $this->expectException(CurriculumImportException::class);
        OfficialTymmProgramDocument::fromArray($raw);
    }

    public function testFingerprintChangesWhenAFileChanges(): void
    {
        $loader = new OfficialTymmProgramYamlLoader();
        $source = $this->dir().'/fen_bilimleri/grade-5.yaml';
        $copy = sys_get_temp_dir().'/tymm-fp-'.bin2hex(random_bytes(4)).'/fen_bilimleri';
        mkdir($copy, 0777, true);
        copy($source, $copy.'/grade-5.yaml');
        $before = $loader->fingerprint([$copy.'/grade-5.yaml']);
        file_put_contents($copy.'/grade-5.yaml', "\n", \FILE_APPEND);
        self::assertNotSame($before, $loader->fingerprint([$copy.'/grade-5.yaml']));
        self::assertSame($before, $loader->fingerprint([$source]));
    }

    private function dir(): string
    {
        return \dirname(__DIR__, 3).'/'.OfficialTymmProgramYamlLoader::RELATIVE_DIR;
    }

    /**
     * @return array<mixed>
     */
    private function raw(string $relative): array
    {
        $raw = Yaml::parseFile($this->dir().'/'.$relative);
        self::assertIsArray($raw);

        return $raw;
    }
}
