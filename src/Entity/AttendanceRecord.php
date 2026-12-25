<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\AttendanceStatus;
use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * M06 yoklama: one student's attendance in one classroom on one school day.
 *
 * @internal prefer AttendanceManager
 */
#[ORM\Entity]
#[ORM\Table(name: 'attendance_records')]
#[ORM\UniqueConstraint(name: 'uniq_attendance_day', columns: ['classroom_id', 'student_id', 'attended_on'])]
#[ORM\Index(name: 'idx_attendance_student_day', columns: ['student_id', 'attended_on'])]
#[ORM\Index(name: 'idx_attendance_recorded_by', columns: ['recorded_by_id'])]
#[ORM\Index(name: 'idx_attendance_institution', columns: ['institution_id'])]
class AttendanceRecord
{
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

    #[ORM\Column(name: 'attended_on', type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $attendedOn;

    #[ORM\Column(length: 16, enumType: AttendanceStatus::class)]
    private AttendanceStatus $status;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'recorded_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $recordedBy;

    #[ORM\Column(name: 'recorded_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $recordedAt;

    public function __construct(Classroom $classroom, User $student, \DateTimeImmutable $day, AttendanceStatus $status, User $recordedBy, \DateTimeImmutable $now)
    {
        $this->id = new UuidV7();
        $this->institution = $classroom->getInstitution();
        $this->classroom = $classroom;
        $this->student = $student;
        $this->attendedOn = $day;
        $this->status = $status;
        $this->recordedBy = $recordedBy;
        $this->recordedAt = UtcInstant::ensure($now);
    }

    public function change(AttendanceStatus $status, User $recordedBy, \DateTimeImmutable $now): void
    {
        $this->status = $status;
        $this->recordedBy = $recordedBy;
        $this->recordedAt = UtcInstant::ensure($now);
    }

    public function getClassroom(): Classroom
    {
        return $this->classroom;
    }

    public function getStudent(): User
    {
        return $this->student;
    }

    public function getAttendedOn(): \DateTimeImmutable
    {
        return $this->attendedOn;
    }

    public function getStatus(): AttendanceStatus
    {
        return $this->status;
    }
}
