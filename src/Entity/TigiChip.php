<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\TigiSection;
use App\Repository\TigiChipRepository;
use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * One prepared question chip for a Tigi section.
 */
#[ORM\Entity(repositoryClass: TigiChipRepository::class)]
#[ORM\Table(name: 'tigi_chips')]
#[ORM\UniqueConstraint(name: 'uniq_tigi_chip_section_label', columns: ['section', 'label'])]
#[ORM\UniqueConstraint(name: 'uniq_tigi_chip_section_position', columns: ['section', 'position'])]
class TigiChip
{
    public const LABEL_MAX = 80;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\Column(length: 16, enumType: TigiSection::class)]
    private TigiSection $section;

    #[ORM\Column(length: self::LABEL_MAX)]
    private string $label;

    #[ORM\Column]
    private int $position;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    private function __construct(TigiSection $section, string $label, int $position, \DateTimeImmutable $now)
    {
        $this->id = new UuidV7();
        $this->section = $section;
        $this->label = $label;
        $this->position = $position;
        $this->createdAt = UtcInstant::ensure($now);
    }

    public static function create(TigiSection $section, string $label, int $position, \DateTimeImmutable $now): self
    {
        $label = trim($label);
        if ('' === $label || mb_strlen($label) > self::LABEL_MAX) {
            throw new \InvalidArgumentException('Tigi chip label is invalid.');
        }
        if ($position < 1) {
            throw new \InvalidArgumentException('Tigi chip position must be positive.');
        }

        return new self($section, $label, $position, $now);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getSection(): TigiSection
    {
        return $this->section;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function moveTo(int $position): void
    {
        if ($position < 1) {
            throw new \InvalidArgumentException('Tigi chip position must be positive.');
        }
        $this->position = $position;
    }
}
