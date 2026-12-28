<?php

declare(strict_types=1);

namespace App\Service\CurriculumImport;

use App\Exception\CurriculumImportException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Reads TYMM-2026 grade 1-12 program files. Read-only: it never touches the database.
 */
final class OfficialTymmProgramYamlLoader
{
    public const RELATIVE_DIR = 'data/curriculum/meb/tymm-2026/full';

    public function loadFile(string $absolutePath): OfficialTymmProgramDocument
    {
        if (!is_file($absolutePath) || !is_readable($absolutePath)) {
            throw CurriculumImportException::invalidInput('TYMM program file is missing or unreadable.');
        }
        try {
            $raw = Yaml::parseFile($absolutePath);
        } catch (ParseException) {
            throw CurriculumImportException::invalidInput('TYMM program file YAML is invalid: '.basename($absolutePath));
        }
        if (!\is_array($raw)) {
            throw CurriculumImportException::invalidInput('TYMM program file root must be a mapping.');
        }
        $document = OfficialTymmProgramDocument::fromArray($raw);
        $expected = basename(\dirname($absolutePath)).'/grade-'.$document->gradeLevel.'.yaml';
        if ($expected !== basename(\dirname($absolutePath)).'/'.basename($absolutePath)
            || basename(\dirname($absolutePath)) !== $document->subjectCode) {
            throw CurriculumImportException::invalidInput('TYMM program file path does not match subject and grade: '.basename($absolutePath));
        }

        return $document;
    }

    /**
     * @return array<string, OfficialTymmProgramDocument> keyed by "<subject>/grade-<n>.yaml"
     */
    public function loadDirectory(string $absoluteDir): array
    {
        $files = glob(rtrim($absoluteDir, '/\\').'/*/grade-*.yaml') ?: [];
        sort($files);
        if ([] === $files) {
            throw CurriculumImportException::invalidInput('No TYMM program files found.');
        }
        $documents = [];
        $programCodes = [];
        foreach ($files as $file) {
            $document = $this->loadFile($file);
            if (isset($programCodes[$document->programCode])) {
                throw CurriculumImportException::invalidInput('Duplicate program code: '.$document->programCode);
            }
            $programCodes[$document->programCode] = true;
            $documents[basename(\dirname($file)).'/'.basename($file)] = $document;
        }

        return $documents;
    }

    /**
     * Stable fingerprint of the files that a plan was computed from.
     *
     * @param list<string> $absolutePaths
     */
    public function fingerprint(array $absolutePaths): string
    {
        sort($absolutePaths);
        $parts = [];
        foreach ($absolutePaths as $path) {
            $hash = hash_file('sha256', $path);
            if (false === $hash) {
                throw CurriculumImportException::invalidInput('TYMM program file is unreadable.');
            }
            $parts[] = basename(\dirname($path)).'/'.basename($path).':'.$hash;
        }

        return hash('sha256', implode("\n", $parts));
    }
}
