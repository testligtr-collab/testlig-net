<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\LocationLevel;
use App\Enum\SchoolSuggestionStatus;
use App\Enum\SchoolType;
use App\Repository\SchoolSuggestionRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * A school that a student or teacher could not find in the list ("Okulum listede yok").
 * Stores only school information: province, district, name and type. No personal note.
 */
#[ORM\Entity(repositoryClass: SchoolSuggestionRepository::class)]
#[ORM\Table(name: 'school_suggestions')]
#[ORM\Index(name: 'idx_school_suggestions_status', columns: ['status', 'created_at'])]
#[ORM\Index(name: 'idx_school_suggestions_user', columns: ['suggested_by_user_id'])]
#[ORM\Index(name: 'IDX_SCHOOL_SUGGESTIONS_PROVINCE', columns: ['province_location_id'])]
#[ORM\Index(name: 'idx_school_suggestions_district', columns: ['district_location_id'])]
#[ORM\Index(name: 'idx_school_suggestions_linked', columns: ['linked_location_id'])]
class SchoolSuggestion
{
    public const NAME_MAX = 150;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'suggested_by_user_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $suggestedBy;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'province_location_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private Location $province;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'district_location_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private Location $district;

    #[ORM\Column(length: self::NAME_MAX)]
    private string $name;

    #[ORM\Column(name: 'school_type', length: 16, nullable: true, enumType: SchoolType::class)]
    private ?SchoolType $schoolType;

    #[ORM\Column(length: 16, enumType: SchoolSuggestionStatus::class)]
    private SchoolSuggestionStatus $status;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'linked_location_id', referencedColumnName: 'id', nullable: true, onDelete: 'RESTRICT')]
    private ?Location $linkedLocation = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column(name: 'decided_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $decidedAt = null;

    private function __construct(
        ?User $suggestedBy,
        Location $province,
        Location $district,
        string $name,
        ?SchoolType $schoolType,
        \DateTimeImmutable $now,
    ) {
        $this->id = new UuidV7();
        $this->suggestedBy = $suggestedBy;
        $this->province = $province;
        $this->district = $district;
        $this->name = $name;
        $this->schoolType = $schoolType;
        $this->status = SchoolSuggestionStatus::Bekliyor;
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    public static function create(
        ?User $suggestedBy,
        Location $province,
        Location $district,
        string $name,
        ?SchoolType $schoolType,
        \DateTimeImmutable $now,
    ): self {
        $trimmed = trim($name);
        if ('' === $trimmed || mb_strlen($trimmed, 'UTF-8') > self::NAME_MAX) {
            throw new \InvalidArgumentException('School name must be 1 to 150 characters.');
        }
        if (LocationLevel::Province !== $province->getLevel() || LocationLevel::District !== $district->getLevel()) {
            throw new \InvalidArgumentException('A suggestion needs a province and a district.');
        }
        if (!$district->getParent()?->getId()->equals($province->getId())) {
            throw new \InvalidArgumentException('The district must belong to the province.');
        }

        return new self($suggestedBy, $province, $district, $trimmed, $schoolType, $now);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getSuggestedBy(): ?User
    {
        return $this->suggestedBy;
    }

    public function getProvince(): Location
    {
        return $this->province;
    }

    public function getDistrict(): Location
    {
        return $this->district;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getSchoolType(): ?SchoolType
    {
        return $this->schoolType;
    }

    public function getStatus(): SchoolSuggestionStatus
    {
        return $this->status;
    }

    public function getLinkedLocation(): ?Location
    {
        return $this->linkedLocation;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getDecidedAt(): ?\DateTimeImmutable
    {
        return $this->decidedAt;
    }

    public function isPending(): bool
    {
        return SchoolSuggestionStatus::Bekliyor === $this->status;
    }

    public function approve(Location $school, \DateTimeImmutable $now): void
    {
        $this->decide(SchoolSuggestionStatus::Onaylandi, $school, $now);
    }

    public function mergeInto(Location $school, \DateTimeImmutable $now): void
    {
        $this->decide(SchoolSuggestionStatus::Birlestirildi, $school, $now);
    }

    public function reject(\DateTimeImmutable $now): void
    {
        $this->assertPending();
        $this->status = SchoolSuggestionStatus::Reddedildi;
        $this->linkedLocation = null;
        $this->decidedAt = $now;
        $this->updatedAt = $now;
    }

    private function decide(SchoolSuggestionStatus $status, Location $school, \DateTimeImmutable $now): void
    {
        $this->assertPending();
        if (LocationLevel::School !== $school->getLevel()) {
            throw new \InvalidArgumentException('A suggestion can only be linked to a school.');
        }
        $this->status = $status;
        $this->linkedLocation = $school;
        $this->decidedAt = $now;
        $this->updatedAt = $now;
    }

    private function assertPending(): void
    {
        if (!$this->isPending()) {
            throw new \DomainException('This suggestion has already been decided.');
        }
    }
}
