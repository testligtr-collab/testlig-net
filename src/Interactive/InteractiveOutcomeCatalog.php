<?php

declare(strict_types=1);

namespace App\Interactive;

use App\Entity\LearningContent;
use App\Enum\LearningContentType;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Suggested official outcome codes for imported games and simulation tasks.
 * Missing keys stay empty; this catalog never invents a code.
 */
final class InteractiveOutcomeCatalog
{
    /** @var array<string, mixed>|null */
    private ?array $map = null;

    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    public function suggestedCode(LearningContent $content): ?string
    {
        $codes = $this->suggestedCodes($content);

        return $codes[0] ?? null;
    }

    /**
     * @return list<string>
     */
    public function suggestedCodes(LearningContent $content): array
    {
        $key = $this->mappingKey($content);
        if (null === $key) {
            return [];
        }
        $section = LearningContentType::EducationalGame === $content->getContentType()
            ? 'oyunlar'
            : 'simulasyon_gorevleri';
        $map = $this->map();
        $group = $map[$section] ?? null;
        if (!\is_array($group)) {
            return [];
        }
        $row = $group[$key] ?? null;
        if (!\is_array($row)) {
            return [];
        }
        $raw = $row['kazanimlar'] ?? null;
        if (!\is_array($raw)) {
            return [];
        }
        $codes = [];
        foreach ($raw as $code) {
            if (\is_string($code) && '' !== $code) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    private function mappingKey(LearningContent $content): ?string
    {
        $revision = $content->getCurrentRevision();
        $reference = $revision?->getSourceReference();
        if (!\is_string($reference) || '' === $reference) {
            return null;
        }
        $grade = $content->getGradeLevel()->value;
        if (str_starts_with($reference, 'game:')) {
            $parts = explode(':', $reference);
            $slug = $parts[2] ?? '';
            if ('' === $slug) {
                return null;
            }

            return 'sinif-'.$grade.'/'.$slug;
        }
        if (str_starts_with($reference, 'task:')) {
            $taskKey = substr($reference, 5);
            if ('' === $taskKey) {
                return null;
            }

            return 'sinif-'.$grade.'/'.$taskKey;
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function map(): array
    {
        if (null !== $this->map) {
            return $this->map;
        }
        $file = $this->projectDir.\DIRECTORY_SEPARATOR.'resources'.\DIRECTORY_SEPARATOR.'interactive'.\DIRECTORY_SEPARATOR.'kazanim-eslesme.json';
        if (!is_file($file)) {
            $this->map = [];

            return $this->map;
        }
        $raw = file_get_contents($file);
        if (!\is_string($raw)) {
            $this->map = [];

            return $this->map;
        }
        try {
            $decoded = json_decode($raw, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $this->map = [];

            return $this->map;
        }
        $this->map = \is_array($decoded) ? $decoded : [];

        return $this->map;
    }
}
