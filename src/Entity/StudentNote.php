<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\StudentNoteRepository;
use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * M07: a short note from a teacher (or the institution's leadership) to one student of a class.
 * Visible to that student, its author and the institution's leadership.
 *
 * @internal prefer StudentNoteManager
 */
#[ORM\Entity(repositoryClass: StudentNoteRepository::class)]
#[ORM\Table(name: 'student_notes')]
#[ORM\Index(name: 'idx_student_note_student_created', columns: ['student_id', 'created_at'])]
#[ORM\Index(name: 'idx_student_note_classroom_created', columns: ['classroom_id', 'created_at'])]
#[ORM\Index(name: 'idx_student_note_author', columns: ['author_id'])]
#[ORM\Index(name: 'idx_student_note_institution', columns: ['institution_id'])]
class StudentNote
{
    public const BODY_MAX = 1000;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'institution_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Institution $institution;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'classroom_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Classroom $classroom;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'student_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $student;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'author_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $author;

    #[ORM\Column(type: Types::TEXT)]
    private string $body;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'read_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $readAt = null;

    private function __construct(Classroom $classroom, User $student, User $author, string $body, \DateTimeImmutable $now)
    {
        $this->id = new UuidV7();
        $this->institution = $classroom->getInstitution();
        $this->classroom = $classroom;
        $this->student = $student;
        $this->author = $author;
        $this->body = $body;
        $this->createdAt = UtcInstant::ensure($now);
    }

    /**
     * @internal prefer StudentNoteManager
     */
    public static function write(Classroom $classroom, User $student, User $author, string $body, \DateTimeImmutable $now): self
    {
        return new self($classroom, $student, $author, $body, $now);
    }

    public function markRead(\DateTimeImmutable $now): void
    {
        $this->readAt ??= UtcInstant::ensure($now);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getClassroom(): Classroom
    {
        return $this->classroom;
    }

    public function getStudent(): User
    {
        return $this->student;
    }

    public function getAuthor(): User
    {
        return $this->author;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getReadAt(): ?\DateTimeImmutable
    {
        return $this->readAt;
    }
}
