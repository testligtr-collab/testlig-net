<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\CurriculumOutcomeThemeLinkRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * One official outcome as it appears in one theme (unit) of the same program.
 *
 * TYMM lists an outcome in several themes (Türkçe) with theme-specific process
 * components. The outcome row itself lives once under the topic of its first theme;
 * this row records every theme occurrence, its order inside the theme, the official
 * MEB code as printed, and the components text for that theme.
 * Composite FKs (see CurriculumCourseCompositeForeignKeyListener) keep unit and
 * outcome inside the same program.
 */
#[ORM\Entity(repositoryClass: CurriculumOutcomeThemeLinkRepository::class)]
#[ORM\Table(name: 'curriculum_outcome_theme_links')]
#[ORM\UniqueConstraint(name: 'uniq_cotl_outcome_unit', columns: ['outcome_id', 'unit_id'])]
#[ORM\UniqueConstraint(name: 'uniq_cotl_unit_position', columns: ['unit_id', 'position'])]
#[ORM\Index(name: 'idx_cotl_program', columns: ['curriculum_program_id'])]
class CurriculumOutcomeThemeLink
{
    public const MAX_COMPONENTS = 40;
    public const MAX_COMPONENT_LENGTH = 2000;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'outcome_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private CurriculumLearningOutcome $outcome;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'unit_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private CurriculumUnit $unit;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'curriculum_program_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private CurriculumProgram $curriculumProgram;

    #[ORM\Column(name: 'official_code', length: 64)]
    private string $officialCode;

    #[ORM\Column]
    private int $position;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $components;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    /**
     * @param list<string> $components
     */
    private function __construct(
        CurriculumLearningOutcome $outcome,
        CurriculumUnit $unit,
        string $officialCode,
        int $position,
        array $components,
        \DateTimeImmutable $now,
    ) {
        $this->id = new UuidV7();
        $this->outcome = $outcome;
        $this->unit = $unit;
        $this->curriculumProgram = $unit->getProgram();
        $this->officialCode = $officialCode;
        $this->position = $position;
        $this->components = $components;
        $this->createdAt = $now;
    }

    /**
     * @param list<string> $components
     */
    public static function create(
        CurriculumLearningOutcome $outcome,
        CurriculumUnit $unit,
        string $officialCode,
        int $position,
        array $components,
        \DateTimeImmutable $now,
    ): self {
        if (!$outcome->getCurriculumProgram()->getId()->equals($unit->getProgram()->getId())) {
            throw new \InvalidArgumentException('Outcome and theme must belong to the same program.');
        }
        $officialCode = trim($officialCode);
        if ('' === $officialCode || \strlen($officialCode) > 64) {
            throw new \InvalidArgumentException('Official code is invalid.');
        }
        if ($position < 1) {
            throw new \InvalidArgumentException('Position must be positive.');
        }
        if (\count($components) > self::MAX_COMPONENTS) {
            throw new \InvalidArgumentException('Too many components.');
        }
        $clean = [];
        foreach ($components as $component) {
            $component = trim($component);
            if ('' === $component || mb_strlen($component) > self::MAX_COMPONENT_LENGTH) {
                throw new \InvalidArgumentException('Component text is invalid.');
            }
            $clean[] = $component;
        }

        return new self($outcome, $unit, $officialCode, $position, $clean, $now);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getOutcome(): CurriculumLearningOutcome
    {
        return $this->outcome;
    }

    public function getUnit(): CurriculumUnit
    {
        return $this->unit;
    }

    public function getCurriculumProgram(): CurriculumProgram
    {
        return $this->curriculumProgram;
    }

    public function getOfficialCode(): string
    {
        return $this->officialCode;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    /**
     * @return list<string>
     */
    public function getComponents(): array
    {
        return $this->components;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
