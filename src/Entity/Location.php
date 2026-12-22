<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\LocationLevel;
use App\Enum\SchoolStage;
use App\Enum\SchoolType;
use App\Repository\LocationRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * Global province, district, or school. Institution branches and class nodes are not stored here.
 */
#[ORM\Entity(repositoryClass: LocationRepository::class)]
#[ORM\Table(name: 'locations')]
#[ORM\Index(name: 'idx_locations_parent', columns: ['parent_id'])]
#[ORM\Index(name: 'idx_locations_parent_level_active', columns: ['parent_id', 'level', 'active'])]
#[ORM\UniqueConstraint(name: 'uniq_locations_meb_code', columns: ['meb_code'])]
class Location
{
    public const NAME_MAX = 150;
    public const MEB_CODE_MAX = 32;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(name: 'parent_id', referencedColumnName: 'id', nullable: true, onDelete: 'RESTRICT')]
    private ?self $parent;

    #[ORM\Column(length: 16, enumType: LocationLevel::class)]
    private LocationLevel $level;

    #[ORM\Column(length: self::NAME_MAX)]
    private string $name;

    #[ORM\Column]
    private bool $active;

    /** Only meaningful for schools; provinces and districts keep null. */
    #[ORM\Column(name: 'school_type', length: 16, nullable: true, enumType: SchoolType::class)]
    private ?SchoolType $schoolType = null;

    #[ORM\Column(name: 'meb_code', length: self::MEB_CODE_MAX, nullable: true)]
    private ?string $mebCode = null;

    /**
     * School stages: ilkokul, ortaokul, lise. Null when unknown.
     *
     * @var list<string>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $stages = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    private function __construct(
        LocationLevel $level,
        string $name,
        ?self $parent,
        bool $active,
        \DateTimeImmutable $now,
        ?Uuid $id = null,
    ) {
        $trimmed = trim($name);
        if ('' === $trimmed || mb_strlen($trimmed, 'UTF-8') > self::NAME_MAX) {
            throw new \InvalidArgumentException('Location name must be 1 to 150 characters.');
        }
        $this->id = $id ?? new UuidV7();
        $this->level = $level;
        $this->name = $trimmed;
        $this->parent = $parent;
        $this->active = $active;
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    public static function create(
        LocationLevel $level,
        string $name,
        ?self $parent,
        \DateTimeImmutable $now,
        bool $active = true,
        ?Uuid $id = null,
    ): self {
        return new self($level, $name, $parent, $active, $now, $id);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getParent(): ?self
    {
        return $this->parent;
    }

    public function getLevel(): LocationLevel
    {
        return $this->level;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    /**
     * @internal test and future catalog maintenance
     */
    public function deactivate(): void
    {
        $this->active = false;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function activate(\DateTimeImmutable $now): void
    {
        $this->active = true;
        $this->updatedAt = $now;
    }

    public function deactivateAt(\DateTimeImmutable $now): void
    {
        $this->active = false;
        $this->updatedAt = $now;
    }

    public function getSchoolType(): ?SchoolType
    {
        return $this->schoolType;
    }

    public function getMebCode(): ?string
    {
        return $this->mebCode;
    }

    /**
     * @return list<SchoolStage>
     */
    public function getStages(): array
    {
        $stages = [];
        foreach ($this->stages ?? [] as $value) {
            $stage = \is_string($value) ? SchoolStage::tryFrom($value) : null;
            if ($stage instanceof SchoolStage) {
                $stages[$stage->value] = $stage;
            }
        }

        $ordered = [];
        foreach (SchoolStage::cases() as $case) {
            if (isset($stages[$case->value])) {
                $ordered[] = $case;
            }
        }

        return $ordered;
    }

    public function rename(string $name, \DateTimeImmutable $now): void
    {
        $trimmed = trim($name);
        if ('' === $trimmed || mb_strlen($trimmed, 'UTF-8') > self::NAME_MAX) {
            throw new \InvalidArgumentException('Location name must be 1 to 150 characters.');
        }
        $this->name = $trimmed;
        $this->updatedAt = $now;
    }

    public function moveToDistrict(self $district, \DateTimeImmutable $now): void
    {
        if (LocationLevel::School !== $this->level || LocationLevel::District !== $district->getLevel()) {
            throw new \InvalidArgumentException('Only a school can be placed under a district.');
        }
        $this->parent = $district;
        $this->updatedAt = $now;
    }

    /**
     * @param list<SchoolStage> $stages
     */
    public function updateSchoolDetails(?SchoolType $type, ?string $mebCode, array $stages, \DateTimeImmutable $now): void
    {
        if (LocationLevel::School !== $this->level) {
            throw new \InvalidArgumentException('School details can only be set on a school.');
        }

        $code = null === $mebCode ? null : trim($mebCode);
        if ('' === $code) {
            $code = null;
        }
        if (null !== $code && (mb_strlen($code, 'UTF-8') > self::MEB_CODE_MAX || 1 !== preg_match('/^[A-Za-z0-9-]+$/', $code))) {
            throw new \InvalidArgumentException('MEB code must be at most 32 letters, digits or hyphens.');
        }

        $values = [];
        foreach (SchoolStage::cases() as $case) {
            foreach ($stages as $stage) {
                if ($stage === $case) {
                    $values[] = $case->value;
                }
            }
        }

        $this->schoolType = $type;
        $this->mebCode = $code;
        $this->stages = [] === $values ? null : $values;
        $this->updatedAt = $now;
    }
}
