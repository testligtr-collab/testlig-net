<?php

declare(strict_types=1);

namespace App\School;

use App\Entity\Location;
use App\Enum\LocationLevel;
use App\Enum\SchoolType;
use App\Repository\LocationRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * School lookup for signed-in students and teachers. Returns at most 20 active schools per page.
 */
final class SchoolSearch
{
    public const LIMIT = 20;

    public function __construct(
        private readonly Connection $connection,
        private readonly EntityManagerInterface $em,
        private readonly LocationRepository $locations,
    ) {
    }

    /**
     * @return array{schools: list<array{id: string, name: string, type: string|null, typeLabel: string|null, district: string, province: string}>, page: int, hasMore: bool}
     */
    public function search(?string $districtId, ?string $provinceId, ?string $type, string $query, int $page): array
    {
        $page = max(1, min($page, 500));
        $where = [
            "s.level = 'school'",
            's.active = 1',
            'd.active = 1',
            'p.active = 1',
            "d.level = 'district'",
            "p.level = 'province'",
        ];
        $params = [];

        if (null !== $districtId && Uuid::isValid($districtId)) {
            $where[] = 'd.id = :district';
            $params['district'] = Uuid::fromString($districtId)->toBinary();
        } elseif (null !== $provinceId && Uuid::isValid($provinceId)) {
            $where[] = 'p.id = :province';
            $params['province'] = Uuid::fromString($provinceId)->toBinary();
        }

        $schoolType = SchoolType::tryFrom((string) $type);
        if ($schoolType instanceof SchoolType) {
            $where[] = 's.school_type = :type';
            $params['type'] = $schoolType->value;
        }

        $query = trim(mb_substr($query, 0, 100));
        if ('' !== $query) {
            $where[] = 's.name LIKE :q';
            $params['q'] = '%'.addcslashes($query, '%_\\').'%';
        }

        $sql = 'SELECT s.id AS id, s.name, s.school_type, d.name AS district, p.name AS province'
            .' FROM locations s JOIN locations d ON d.id = s.parent_id JOIN locations p ON p.id = d.parent_id'
            .' WHERE '.implode(' AND ', $where)
            .' ORDER BY s.name ASC, s.id ASC'
            .' LIMIT '.(self::LIMIT + 1).' OFFSET '.(($page - 1) * self::LIMIT);

        $rows = $this->connection->fetchAllAssociative($sql, $params);
        $hasMore = \count($rows) > self::LIMIT;
        $rows = \array_slice($rows, 0, self::LIMIT);

        $schools = [];
        foreach ($rows as $row) {
            $rowType = \is_string($row['school_type']) ? SchoolType::tryFrom($row['school_type']) : null;
            $schools[] = [
                'id' => self::uuidString($row['id']),
                'name' => (string) $row['name'],
                'type' => $rowType?->value,
                'typeLabel' => $rowType?->label(),
                'district' => (string) $row['district'],
                'province' => (string) $row['province'],
            ];
        }

        return ['schools' => $schools, 'page' => $page, 'hasMore' => $hasMore];
    }

    public function findActiveSchool(string $schoolId): ?Location
    {
        if (!Uuid::isValid($schoolId)) {
            return null;
        }
        $hex = $this->connection->fetchOne(
            "SELECT s.id FROM locations s
             JOIN locations d ON d.id = s.parent_id
             JOIN locations p ON p.id = d.parent_id
             WHERE s.id = :id AND s.level = 'school' AND d.level = 'district' AND p.level = 'province'
               AND s.active = 1 AND d.active = 1 AND p.active = 1 AND p.parent_id IS NULL",
            ['id' => Uuid::fromString($schoolId)->toBinary()],
        );

        return \is_string($hex) && '' !== $hex ? $this->load($hex) : null;
    }

    public function findDistrict(string $districtId, string $provinceId): ?Location
    {
        if (!Uuid::isValid($districtId) || !Uuid::isValid($provinceId)) {
            return null;
        }
        $hex = $this->connection->fetchOne(
            "SELECT d.id FROM locations d
             JOIN locations p ON p.id = d.parent_id
             WHERE d.id = :district AND p.id = :province AND d.level = 'district' AND p.level = 'province'
               AND d.active = 1 AND p.active = 1 AND p.parent_id IS NULL",
            [
                'district' => Uuid::fromString($districtId)->toBinary(),
                'province' => Uuid::fromString($provinceId)->toBinary(),
            ],
        );

        return \is_string($hex) && '' !== $hex ? $this->load($hex) : null;
    }

    /**
     * Active provinces, or active districts of one active province. Schools are never listed here.
     *
     * @return list<array{id: string, name: string}>
     */
    public function places(?string $parentId): array
    {
        $parent = null;
        if (null !== $parentId && '' !== $parentId) {
            if (!Uuid::isValid($parentId)) {
                return [];
            }
            $parent = Uuid::fromString($parentId);
        }

        $rows = [];
        foreach ($this->locations->findActiveChildren($parent) as $location) {
            if (LocationLevel::School === $location->getLevel()) {
                continue;
            }
            $rows[] = [
                'id' => $location->getId()->toRfc4122(),
                'name' => $location->getName(),
            ];
        }

        return $rows;
    }

    private function load(string $id): ?Location
    {
        $location = $this->em->find(Location::class, Uuid::fromString(self::uuidString($id)));

        return $location instanceof Location ? $location : null;
    }

    /**
     * Raw UUID columns come back as 16 bytes; a hexadecimal or dashed value is accepted as well.
     */
    private static function uuidString(mixed $value): string
    {
        $value = (string) $value;
        if (16 === \strlen($value)) {
            return Uuid::fromBinary($value)->toRfc4122();
        }
        if (32 === \strlen($value) && ctype_xdigit($value)) {
            $value = substr($value, 0, 8).'-'.substr($value, 8, 4).'-'.substr($value, 12, 4).'-'.substr($value, 16, 4).'-'.substr($value, 20);
        }

        return Uuid::fromString($value)->toRfc4122();
    }
}
