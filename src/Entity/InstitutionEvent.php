<?php

declare(strict_types=1);

namespace App\Entity;

use App\Calendar\InstitutionCalendarException;
use App\Enum\InstitutionEventKind;
use App\Repository\InstitutionEventRepository;
use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * One institution calendar event. A null classroom means the whole institution.
 * Cancellation sets cancelledAt; the row is kept.
 */
#[ORM\Entity(repositoryClass: InstitutionEventRepository::class)]
#[ORM\Table(name: 'institution_events')]
#[ORM\Index(name: 'idx_institution_event_institution_start', columns: ['institution_id', 'starts_on'])]
#[ORM\Index(name: 'idx_institution_event_classroom', columns: ['classroom_id'])]
#[ORM\Index(name: 'idx_institution_event_author', columns: ['author_id'])]
class InstitutionEvent
{
    public const TITLE_MAX = 120;
    public const DESCRIPTION_MAX = 1000;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'institution_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Institution $institution;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'classroom_id', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
    private ?Classroom $classroom;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'author_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $author;

    #[ORM\Column(length: self::TITLE_MAX)]
    private string $title;

    #[ORM\Column(type: Types::STRING, length: self::DESCRIPTION_MAX, nullable: true)]
    private ?string $description;

    #[ORM\Column(name: 'starts_on', type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $startsOn;

    #[ORM\Column(name: 'ends_on', type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $endsOn;

    #[ORM\Column(length: 16, enumType: InstitutionEventKind::class)]
    private InstitutionEventKind $kind;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'cancelled_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $cancelledAt = null;

    private function __construct(
        Institution $institution,
        ?Classroom $classroom,
        User $author,
        string $title,
        ?string $description,
        \DateTimeImmutable $startsOn,
        ?\DateTimeImmutable $endsOn,
        InstitutionEventKind $kind,
        \DateTimeImmutable $now,
    ) {
        $this->id = new UuidV7();
        $this->institution = $institution;
        $this->classroom = $classroom;
        $this->author = $author;
        $this->title = $title;
        $this->description = $description;
        $this->startsOn = $startsOn;
        $this->endsOn = $endsOn;
        $this->kind = $kind;
        $this->createdAt = UtcInstant::ensure($now);
    }

    public static function schedule(
        Institution $institution,
        ?Classroom $classroom,
        User $author,
        string $title,
        ?string $description,
        \DateTimeImmutable $startsOn,
        ?\DateTimeImmutable $endsOn,
        InstitutionEventKind $kind,
        \DateTimeImmutable $now,
    ): self {
        if (null !== $classroom && !$classroom->getInstitution()->getId()->equals($institution->getId())) {
            throw InstitutionCalendarException::because('Sınıf bu kuruma ait değil.');
        }

        return new self($institution, $classroom, $author, $title, $description, $startsOn, $endsOn, $kind, $now);
    }

    public function cancel(\DateTimeImmutable $now): void
    {
        if (null !== $this->cancelledAt) {
            throw InstitutionCalendarException::because('Etkinlik zaten iptal edildi.');
        }
        $this->cancelledAt = UtcInstant::ensure($now);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getInstitution(): Institution
    {
        return $this->institution;
    }

    public function getClassroom(): ?Classroom
    {
        return $this->classroom;
    }

    public function getAuthor(): User
    {
        return $this->author;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function getStartsOn(): \DateTimeImmutable
    {
        return $this->startsOn;
    }

    public function getEndsOn(): ?\DateTimeImmutable
    {
        return $this->endsOn;
    }

    public function lastDay(): \DateTimeImmutable
    {
        return $this->endsOn ?? $this->startsOn;
    }

    public function getKind(): InstitutionEventKind
    {
        return $this->kind;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getCancelledAt(): ?\DateTimeImmutable
    {
        return $this->cancelledAt;
    }

    public function isCancelled(): bool
    {
        return null !== $this->cancelledAt;
    }
}
