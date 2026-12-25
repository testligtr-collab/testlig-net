<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\ExamTarget;
use App\Enum\GradeLevel;
use App\Enum\TeachingKind;
use App\Exception\TeacherProfessionalProfileException;
use App\Repository\TeacherProfessionalProfileRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * One professional subject and grade selection per teacher.
 *
 * Name, email, phone, and password stay on User. Controllers must use
 * {@see \App\Service\TeacherProfessionalProfileManager}.
 */
#[ORM\Entity(repositoryClass: TeacherProfessionalProfileRepository::class)]
#[ORM\Table(name: 'teacher_professional_profiles')]
#[ORM\UniqueConstraint(name: 'uniq_teacher_professional_profiles_user', columns: ['user_id'])]
#[ORM\Index(name: 'idx_teacher_professional_profiles_subject', columns: ['subject_id'])]
#[ORM\Index(name: 'idx_teacher_professional_profiles_school', columns: ['school_location_id'])]
class TeacherProfessionalProfile
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'subject_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private Subject $subject;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'school_location_id', referencedColumnName: 'id', nullable: true, onDelete: 'RESTRICT')]
    private ?Location $schoolLocation;

    /**
     * Sorted unique GradeLevel backing values.
     *
     * @var list<int>
     */
    #[ORM\Column(name: 'grade_levels', type: Types::JSON)]
    private array $gradeLevels;

    #[ORM\Column(name: 'teaching_kind', length: 16, nullable: true, enumType: TeachingKind::class)]
    private ?TeachingKind $teachingKind = null;

    /**
     * Exam targets: lgs, tyt, ayt. Null when not chosen yet.
     *
     * @var list<mixed>|null
     */
    #[ORM\Column(name: 'exam_targets', type: Types::JSON, nullable: true)]
    private ?array $examTargets = null;

    /** M07 profil onayı: a SuperAdmin checked branch, grades and school. Cleared when they change. */
    #[ORM\Column(name: 'verified_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $verifiedAt = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'verified_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $verifiedBy = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    /**
     * @param list<GradeLevel> $gradeLevels
     */
    private function __construct(
        User $user,
        Subject $subject,
        array $gradeLevels,
        \DateTimeImmutable $now,
        ?Location $schoolLocation = null,
        ?Uuid $id = null,
    ) {
        $this->id = $id ?? new UuidV7();
        $this->user = $user;
        $this->subject = $subject;
        $this->schoolLocation = $schoolLocation;
        $this->gradeLevels = self::normalizeGradeValues($gradeLevels);
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    /**
     * @param list<GradeLevel> $gradeLevels
     *
     * @internal prefer TeacherProfessionalProfileManager
     */
    public static function create(
        User $user,
        Subject $subject,
        array $gradeLevels,
        \DateTimeImmutable $now,
        ?Location $schoolLocation = null,
        ?Uuid $id = null,
    ): self {
        return new self($user, $subject, $gradeLevels, $now, $schoolLocation, $id);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    #[Ignore]
    public function getUser(): User
    {
        return $this->user;
    }

    public function getSubject(): Subject
    {
        return $this->subject;
    }

    public function getSchoolLocation(): ?Location
    {
        return $this->schoolLocation;
    }

    /**
     * @return list<GradeLevel>
     */
    public function getGradeLevels(): array
    {
        $levels = [];
        foreach ($this->gradeLevels as $value) {
            $level = GradeLevel::tryFrom((int) $value);
            if ($level instanceof GradeLevel) {
                $levels[$level->value] = $level;
            }
        }
        ksort($levels);

        return array_values($levels);
    }

    public function getTeachingKind(): ?TeachingKind
    {
        return $this->teachingKind;
    }

    /**
     * @return list<ExamTarget>
     */
    public function getExamTargets(): array
    {
        $targets = [];
        foreach ($this->examTargets ?? [] as $value) {
            $target = \is_string($value) ? ExamTarget::tryFrom($value) : null;
            if ($target instanceof ExamTarget) {
                $targets[$target->value] = $target;
            }
        }

        return array_values($targets);
    }

    /**
     * @param list<ExamTarget> $examTargets
     *
     * @internal prefer TeacherProfessionalProfileManager
     */
    public function applyTeachingDetails(?TeachingKind $teachingKind, array $examTargets, \DateTimeImmutable $now): void
    {
        $values = [];
        foreach (ExamTarget::cases() as $case) {
            if (\in_array($case, $examTargets, true)) {
                $values[] = $case->value;
            }
        }
        $this->teachingKind = $teachingKind;
        $this->examTargets = [] === $values ? null : $values;
        $this->updatedAt = $now;
    }

    /**
     * @internal prefer TeacherProfessionalProfileManager
     */
    public function linkSchoolLocation(?Location $schoolLocation, \DateTimeImmutable $now): void
    {
        if ($schoolLocation instanceof Location && \App\Enum\LocationLevel::School !== $schoolLocation->getLevel()) {
            throw new \InvalidArgumentException('The selected location must be a school.');
        }
        if ($this->schoolLocation?->getId()->toRfc4122() !== $schoolLocation?->getId()->toRfc4122()) {
            $this->clearVerification();
        }
        $this->schoolLocation = $schoolLocation;
        $this->updatedAt = $now;
    }

    /**
     * @internal prefer TeacherProfileVerification
     */
    public function verify(User $verifiedBy, \DateTimeImmutable $now): void
    {
        $this->verifiedBy = $verifiedBy;
        $this->verifiedAt = \App\Time\UtcInstant::ensure($now);
    }

    public function clearVerification(): void
    {
        $this->verifiedBy = null;
        $this->verifiedAt = null;
    }

    public function isVerified(): bool
    {
        return null !== $this->verifiedAt;
    }

    public function getVerifiedAt(): ?\DateTimeImmutable
    {
        return $this->verifiedAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * @param list<GradeLevel> $gradeLevels
     *
     * @internal prefer TeacherProfessionalProfileManager
     */
    public function apply(Subject $subject, array $gradeLevels, ?Location $schoolLocation, \DateTimeImmutable $now): void
    {
        if (!$this->subject->getId()->equals($subject->getId())
            || $this->schoolLocation?->getId()->toRfc4122() !== $schoolLocation?->getId()->toRfc4122()
            || $this->gradeLevels !== self::normalizeGradeValues($gradeLevels)
        ) {
            $this->clearVerification();
        }
        $this->subject = $subject;
        $this->schoolLocation = $schoolLocation;
        $this->gradeLevels = self::normalizeGradeValues($gradeLevels);
        $this->updatedAt = $now;
    }

    /**
     * @param list<GradeLevel> $gradeLevels
     *
     * @return list<int>
     */
    private static function normalizeGradeValues(array $gradeLevels): array
    {
        $values = [];
        foreach ($gradeLevels as $gradeLevel) {
            $values[$gradeLevel->value] = $gradeLevel->value;
        }
        if ([] === $values) {
            throw TeacherProfessionalProfileException::invalidGrades();
        }
        $unique = array_values($values);
        sort($unique);

        return $unique;
    }
}
