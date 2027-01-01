<?php

declare(strict_types=1);

namespace App\Report\National;

use App\Enum\LocationLevel;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * Choices for the report filters. Each list depends on the level above it, so a list is empty
 * until its parent is chosen (districts need a province, units need a subject).
 */
final class NationalReportOptions
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public function provinces(): array
    {
        return $this->locations(LocationLevel::Province, null);
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public function districts(?Uuid $provinceId): array
    {
        return null === $provinceId ? [] : $this->locations(LocationLevel::District, $provinceId);
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public function schools(?Uuid $districtId): array
    {
        return null === $districtId ? [] : $this->locations(LocationLevel::School, $districtId);
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public function grades(): array
    {
        $out = [];
        for ($g = 1; $g <= 12; ++$g) {
            $out[] = ['value' => (string) $g, 'label' => $g.'. sınıf'];
        }

        return $out;
    }

    /**
     * Subjects that have a curriculum program (optionally for one grade).
     *
     * @return list<array{value: string, label: string}>
     */
    public function subjects(?int $grade): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT DISTINCT s.id AS id, s.name AS name FROM subjects s
             INNER JOIN curriculum_programs p ON p.subject_id = s.id
             WHERE (:g IS NULL OR p.grade_level = :g)
             ORDER BY s.name ASC',
            ['g' => $grade],
        );

        return $this->pairs($rows);
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public function units(?Uuid $subjectId, ?int $grade): array
    {
        if (null === $subjectId) {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT u.id AS id, CONCAT(p.grade_level, \'. sınıf · \', u.title) AS name FROM curriculum_units u
             INNER JOIN curriculum_programs p ON p.id = u.curriculum_program_id
             WHERE p.subject_id = :s AND (:g IS NULL OR p.grade_level = :g)
             ORDER BY p.grade_level ASC, u.position ASC, u.title ASC',
            ['s' => $subjectId->toBinary(), 'g' => $grade],
        );

        return $this->pairs($rows);
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public function outcomes(?Uuid $unitId): array
    {
        if (null === $unitId) {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT o.id AS id, CONCAT(o.code, \' \', LEFT(o.description, 90)) AS name FROM curriculum_learning_outcomes o
             WHERE o.unit_id = :u ORDER BY o.position ASC, o.code ASC',
            ['u' => $unitId->toBinary()],
        );

        return $this->pairs($rows);
    }

    /**
     * Tests that have at least one counted result.
     *
     * @return list<array{value: string, label: string}>
     */
    public function assessments(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT a.id AS id, COALESCE(pr.title, cr.title, \'Başlıksız test\') AS name FROM assessments a
             LEFT JOIN assessment_revisions pr ON pr.id = a.published_revision_id
             LEFT JOIN assessment_revisions cr ON cr.id = a.current_revision_id
             WHERE EXISTS (SELECT 1 FROM assessment_attempts t WHERE t.assessment_id = a.id AND t.submitted_at IS NOT NULL)
             ORDER BY name ASC
             LIMIT 500',
        );

        return $this->pairs($rows);
    }

    /**
     * Tests with a submitted attempt in this institution.
     *
     * @return list<array{value: string, label: string}>
     */
    public function assessmentsForInstitution(Uuid $institutionId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT a.id AS id, COALESCE(pr.title, cr.title, \'Başlıksız test\') AS name FROM assessments a
             LEFT JOIN assessment_revisions pr ON pr.id = a.published_revision_id
             LEFT JOIN assessment_revisions cr ON cr.id = a.current_revision_id
             WHERE EXISTS (SELECT 1 FROM assessment_attempts t WHERE t.assessment_id = a.id AND t.institution_id = :i AND t.submitted_at IS NOT NULL)
             ORDER BY name ASC
             LIMIT 500',
            ['i' => $institutionId->toBinary()],
        );

        return $this->pairs($rows);
    }

    /**
     * Active branches of an institution.
     *
     * @return list<array{value: string, label: string}>
     */
    public function branches(Uuid $institutionId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            "SELECT id, name FROM institution_branches WHERE institution_id = :i AND status = 'active' ORDER BY name ASC",
            ['i' => $institutionId->toBinary()],
        );

        return $this->pairs($rows);
    }

    /**
     * Classroom ids (hex) linked to a branch of the institution.
     *
     * @return list<string>
     */
    public function branchClassroomHexIds(Uuid $institutionId, Uuid $branchId): array
    {
        return array_map('strval', $this->connection->fetchFirstColumn(
            'SELECT LOWER(HEX(bc.classroom_id)) FROM institution_branch_classrooms bc
             INNER JOIN institution_branches b ON b.id = bc.branch_id
             WHERE b.institution_id = :i AND b.id = :b',
            ['i' => $institutionId->toBinary(), 'b' => $branchId->toBinary()],
        ));
    }

    /**
     * Students enrolled now in the given classrooms, by name.
     *
     * @param list<Uuid> $classroomIds
     *
     * @return list<array{value: string, label: string}>
     */
    public function studentsOf(array $classroomIds): array
    {
        if ([] === $classroomIds) {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(
            "SELECT DISTINCT u.id AS id, CONCAT(u.first_name, ' ', u.last_name) AS name FROM classroom_student_enrollments e
             INNER JOIN institution_memberships m ON m.id = e.student_membership_id
             INNER JOIN users u ON u.id = m.user_id
             WHERE e.classroom_id IN (:c) AND e.status = 'active'
             ORDER BY name ASC",
            ['c' => array_map(static fn (Uuid $id): string => $id->toBinary(), $classroomIds)],
            ['c' => \Doctrine\DBAL\ArrayParameterType::BINARY],
        );

        return $this->pairs($rows);
    }

    /**
     * Display name of one location, for headings and exports.
     */
    public function locationName(?Uuid $id): ?string
    {
        if (null === $id) {
            return null;
        }
        $name = $this->connection->fetchOne('SELECT name FROM locations WHERE id = ?', [$id->toBinary()]);

        return false === $name ? null : (string) $name;
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function locations(LocationLevel $level, ?Uuid $parentId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, name FROM locations WHERE level = :l AND '.(null === $parentId ? 'parent_id IS NULL' : 'parent_id = :p').' ORDER BY name ASC',
            null === $parentId ? ['l' => $level->value] : ['l' => $level->value, 'p' => $parentId->toBinary()],
        );

        return $this->pairs($rows);
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array{value: string, label: string}>
     */
    private function pairs(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[] = ['value' => Uuid::fromBinary((string) $row['id'])->toRfc4122(), 'label' => (string) $row['name']];
        }

        return $out;
    }
}
