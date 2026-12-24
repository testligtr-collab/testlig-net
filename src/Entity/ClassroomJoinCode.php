<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * Görev 83: share code a teacher gives to students to join one classroom of a personal
 * teacher workspace. One code per classroom; rotating replaces the code.
 */
#[ORM\Entity]
#[ORM\Table(name: 'classroom_join_codes')]
#[ORM\UniqueConstraint(name: 'uniq_cjc_classroom', columns: ['classroom_id'])]
#[ORM\UniqueConstraint(name: 'uniq_cjc_code', columns: ['code'])]
class ClassroomJoinCode
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'classroom_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Classroom $classroom;

    #[ORM\Column(length: 12)]
    private string $code;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'rotated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $rotatedAt;

    public function __construct(Classroom $classroom, string $code, \DateTimeImmutable $now)
    {
        $this->id = new UuidV7();
        $this->classroom = $classroom;
        $this->code = $code;
        $this->createdAt = $now;
        $this->rotatedAt = $now;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getClassroom(): Classroom
    {
        return $this->classroom;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getRotatedAt(): \DateTimeImmutable
    {
        return $this->rotatedAt;
    }

    public function rotate(string $code, \DateTimeImmutable $now): void
    {
        $this->code = $code;
        $this->rotatedAt = $now;
    }
}
