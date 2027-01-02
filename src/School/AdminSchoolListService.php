<?php

declare(strict_types=1);

namespace App\School;

use App\Dto\SecurityAuditContext;
use App\Entity\Location;
use App\Entity\SchoolSuggestion;
use App\Entity\StudentProfile;
use App\Entity\TeacherProfessionalProfile;
use App\Entity\User;
use App\Enum\LocationLevel;
use App\Enum\SchoolStage;
use App\Enum\SchoolType;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Repository\SchoolSuggestionRepository;
use App\Service\SecurityAuditRecorder;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Admin school list: listing, add/edit/deactivate, suggestion decisions and file import.
 * Authorization is enforced by the controller (super admin only).
 */
final class AdminSchoolListService
{
    public const PAGE_SIZE = 25;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Connection $connection,
        private readonly SchoolSuggestionRepository $suggestions,
        private readonly SchoolSpreadsheet $spreadsheet,
        private readonly SecurityAuditRecorder $audit,
    ) {
    }

    /**
     * @param array{q: string, type: string, stage: string, status: string, province: string, district: string, page: int, kurum?: string} $filters
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, pages: int, from: int, to: int}
     */
    public function listSchools(array $filters): array
    {
        $where = ["s.level = 'school'", "d.level = 'district'", "p.level = 'province'"];
        $params = [];

        if ('' !== $filters['q']) {
            $where[] = '(s.name LIKE :q OR s.meb_code LIKE :q)';
            $params['q'] = '%'.addcslashes(mb_substr($filters['q'], 0, 100), '%_\\').'%';
        }
        if (null !== SchoolType::tryFrom($filters['type'])) {
            $where[] = 's.school_type = :type';
            $params['type'] = $filters['type'];
        }
        if (null !== SchoolStage::tryFrom($filters['stage'])) {
            $where[] = 'JSON_CONTAINS(s.stages, :stage)';
            $params['stage'] = json_encode($filters['stage']);
        }
        $linked = 'EXISTS (SELECT 1 FROM institutions il WHERE il.school_location_id = s.id)';
        $kurum = $filters['kurum'] ?? '';
        if ('bagli' === $kurum) {
            $where[] = $linked;
        } elseif ('bagli-degil' === $kurum) {
            $where[] = 'NOT '.$linked;
        } elseif ('oneri' === $kurum) {
            $where[] = 'NOT '.$linked;
            $where[] = 'EXISTS (SELECT 1 FROM institutions io WHERE io.school_location_id IS NULL AND io.type <> :personal AND io.name = s.name)';
            $params['personal'] = 'personal_teacher';
        }
        if ('active' === $filters['status']) {
            $where[] = 's.active = 1';
        } elseif ('passive' === $filters['status']) {
            $where[] = 's.active = 0';
        }
        if (Uuid::isValid($filters['district'])) {
            $where[] = 'd.id = :district';
            $params['district'] = Uuid::fromString($filters['district'])->toBinary();
        } elseif (Uuid::isValid($filters['province'])) {
            $where[] = 'p.id = :province';
            $params['province'] = Uuid::fromString($filters['province'])->toBinary();
        }

        $from = ' FROM locations s JOIN locations d ON d.id = s.parent_id JOIN locations p ON p.id = d.parent_id WHERE '.implode(' AND ', $where);
        $total = (int) $this->connection->fetchOne('SELECT COUNT(*)'.$from, $params);
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min(max(1, $filters['page']), $pages);
        $offset = ($page - 1) * self::PAGE_SIZE;

        $rows = $this->connection->fetchAllAssociative(
            'SELECT s.id, s.name, s.school_type, s.stages, s.meb_code, s.active, d.name AS district_name, p.name AS province_name,'
            .' (SELECT COUNT(*) FROM student_profiles sp WHERE sp.school_location_id = s.id)'
            .' + (SELECT COUNT(*) FROM teacher_professional_profiles tp WHERE tp.school_location_id = s.id) AS members'
            .$from.' ORDER BY p.name ASC, d.name ASC, s.name ASC, s.id ASC'
            .' LIMIT '.self::PAGE_SIZE.' OFFSET '.$offset,
            $params,
        );

        $items = [];
        foreach ($rows as $row) {
            $stages = [];
            if (\is_string($row['stages']) && '' !== $row['stages']) {
                $decoded = json_decode($row['stages'], true);
                foreach (\is_array($decoded) ? $decoded : [] as $value) {
                    $stage = \is_string($value) ? SchoolStage::tryFrom($value) : null;
                    if ($stage instanceof SchoolStage) {
                        $stages[] = $stage;
                    }
                }
            }
            $items[] = [
                'id' => Uuid::fromBinary((string) $row['id'])->toRfc4122(),
                'name' => (string) $row['name'],
                'type' => \is_string($row['school_type']) ? SchoolType::tryFrom($row['school_type']) : null,
                'stages' => $stages,
                'meb_code' => $row['meb_code'],
                'active' => (bool) $row['active'],
                'district' => (string) $row['district_name'],
                'province' => (string) $row['province_name'],
                'members' => (int) $row['members'],
            ];
        }

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'from' => 0 === $total ? 0 : $offset + 1,
            'to' => min($total, $offset + self::PAGE_SIZE),
        ];
    }

    /**
     * Provinces with their districts and school counts.
     *
     * @return array{total: int, provinces: list<array{id: string, name: string, count: int, districts: list<array{id: string, name: string, count: int, active: bool}>}>}
     */
    public function tree(): array
    {
        $provinces = $this->connection->fetchAllAssociative("SELECT id, name, active FROM locations WHERE level = 'province' AND parent_id IS NULL ORDER BY name ASC");
        $districts = $this->connection->fetchAllAssociative("SELECT id, parent_id, name, active FROM locations WHERE level = 'district' ORDER BY name ASC");
        $districtCounts = [];
        foreach ($this->connection->fetchAllAssociative("SELECT parent_id, COUNT(*) AS c FROM locations WHERE level = 'school' GROUP BY parent_id") as $row) {
            $districtCounts[(string) $row['parent_id']] = (int) $row['c'];
        }

        $byProvince = [];
        foreach ($districts as $district) {
            $byProvince[(string) $district['parent_id']][] = [
                'id' => Uuid::fromBinary((string) $district['id'])->toRfc4122(),
                'name' => (string) $district['name'],
                'count' => $districtCounts[(string) $district['id']] ?? 0,
                'active' => (bool) $district['active'],
            ];
        }

        $result = [];
        $total = 0;
        foreach ($provinces as $province) {
            $children = $byProvince[(string) $province['id']] ?? [];
            $count = array_sum(array_column($children, 'count'));
            $total += $count;
            $result[] = [
                'id' => Uuid::fromBinary((string) $province['id'])->toRfc4122(),
                'name' => (string) $province['name'],
                'count' => $count,
                'districts' => $children,
            ];
        }

        return ['total' => $total, 'provinces' => $result];
    }

    /**
     * @return list<SchoolSuggestion>
     */
    public function pendingSuggestions(int $limit = 12): array
    {
        return $this->suggestions->findPending($limit);
    }

    public function pendingSuggestionCount(): int
    {
        return $this->suggestions->countPending();
    }

    /**
     * Active schools in a district, for merging a suggestion.
     *
     * @return list<array{id: string, name: string}>
     */
    public function schoolsInDistrict(Location $district): array
    {
        $rows = $this->connection->fetchAllAssociative(
            "SELECT id, name FROM locations WHERE level = 'school' AND active = 1 AND parent_id = :district ORDER BY name ASC LIMIT 500",
            ['district' => $district->getId()->toBinary()],
        );

        return array_map(static fn (array $row): array => [
            'id' => Uuid::fromBinary((string) $row['id'])->toRfc4122(),
            'name' => (string) $row['name'],
        ], $rows);
    }

    /**
     * @return list<Location>
     */
    public function districts(): array
    {
        /** @var list<Location> $rows */
        $rows = $this->em->createQueryBuilder()
            ->select('district', 'province')
            ->from(Location::class, 'district')
            ->innerJoin('district.parent', 'province')
            ->andWhere('district.level = :district')
            ->andWhere('province.level = :province')
            ->setParameter('district', LocationLevel::District)
            ->setParameter('province', LocationLevel::Province)
            ->orderBy('province.name', 'ASC')
            ->addOrderBy('district.name', 'ASC')
            ->getQuery()
            ->getResult();

        return $rows;
    }

    public function findSchool(Uuid $id): ?Location
    {
        $location = $this->em->find(Location::class, $id);

        return $location instanceof Location && LocationLevel::School === $location->getLevel() ? $location : null;
    }

    public function findSuggestion(Uuid $id): ?SchoolSuggestion
    {
        return $this->suggestions->find($id);
    }

    /**
     * @param list<SchoolStage> $stages
     */
    public function createSchool(User $actor, string $districtId, string $name, ?SchoolType $type, ?string $mebCode, array $stages, bool $active): Location
    {
        $district = $this->requireDistrict($districtId);
        $this->assertMebCodeFree($mebCode, null);
        $now = new \DateTimeImmutable();

        try {
            $school = Location::create(LocationLevel::School, $name, $district, $now, $active);
            $school->updateSchoolDetails($type, $mebCode, $stages, $now);
        } catch (\InvalidArgumentException $e) {
            throw new SchoolListException(self::validationMessage($e));
        }

        $this->em->persist($school);
        $this->auditChange($actor, SecurityAuditAction::SchoolListChanged, 'school', $school->getId()->toRfc4122(), ['name', 'school_type', 'meb_code', 'stages', 'active'], 'created');
        $this->em->flush();

        return $school;
    }

    /**
     * @param list<SchoolStage> $stages
     */
    public function updateSchool(User $actor, Location $school, string $districtId, string $name, ?SchoolType $type, ?string $mebCode, array $stages, bool $active): void
    {
        $district = $this->requireDistrict($districtId);
        $this->assertMebCodeFree($mebCode, $school);
        $now = new \DateTimeImmutable();

        try {
            $school->rename($name, $now);
            $school->moveToDistrict($district, $now);
            $school->updateSchoolDetails($type, $mebCode, $stages, $now);
        } catch (\InvalidArgumentException $e) {
            throw new SchoolListException(self::validationMessage($e));
        }
        if ($active) {
            $school->activate($now);
        } else {
            $school->deactivateAt($now);
        }

        $this->auditChange($actor, SecurityAuditAction::SchoolListChanged, 'school', $school->getId()->toRfc4122(), ['name', 'district', 'school_type', 'meb_code', 'stages', 'active'], 'updated');
        $this->em->flush();
    }

    public function setSchoolActive(User $actor, Location $school, bool $active): void
    {
        $now = new \DateTimeImmutable();
        if ($active) {
            $school->activate($now);
        } else {
            $school->deactivateAt($now);
        }
        $this->auditChange($actor, SecurityAuditAction::SchoolListChanged, 'school', $school->getId()->toRfc4122(), ['active'], $active ? 'activated' : 'deactivated');
        $this->em->flush();
    }

    public function approveSuggestion(User $actor, SchoolSuggestion $suggestion): Location
    {
        $this->assertPending($suggestion);
        $now = new \DateTimeImmutable();

        $existing = $this->findSchoolByName($suggestion->getDistrict(), $suggestion->getName());
        if ($existing instanceof Location) {
            $school = $existing;
        } else {
            $school = Location::create(LocationLevel::School, $suggestion->getName(), $suggestion->getDistrict(), $now);
            $school->updateSchoolDetails($suggestion->getSchoolType(), null, [], $now);
            $this->em->persist($school);
        }
        if (!$school->isActive()) {
            $school->activate($now);
        }

        try {
            $suggestion->approve($school, $now);
        } catch (\DomainException $e) {
            throw new SchoolListException('Bu öneri daha önce sonuçlandırılmış.');
        }
        $this->linkSuggester($suggestion, $school, $now);
        $this->auditChange($actor, SecurityAuditAction::SchoolSuggestionDecided, 'school_suggestion', $suggestion->getId()->toRfc4122(), ['status', 'linked_location'], 'approved');
        $this->em->flush();

        return $school;
    }

    public function mergeSuggestion(User $actor, SchoolSuggestion $suggestion, string $schoolId): Location
    {
        $this->assertPending($suggestion);
        $school = Uuid::isValid($schoolId) ? $this->findSchool(Uuid::fromString($schoolId)) : null;
        if (!$school instanceof Location || !$school->isActive()) {
            throw new SchoolListException('Birleştirilecek aktif okulu seçin.');
        }
        if (!$school->getParent()?->getId()->equals($suggestion->getDistrict()->getId())) {
            throw new SchoolListException('Öneri yalnız aynı ilçedeki bir okulla birleştirilebilir.');
        }

        $now = new \DateTimeImmutable();
        $suggestion->mergeInto($school, $now);
        $this->linkSuggester($suggestion, $school, $now);
        $this->auditChange($actor, SecurityAuditAction::SchoolSuggestionDecided, 'school_suggestion', $suggestion->getId()->toRfc4122(), ['status', 'linked_location'], 'merged');
        $this->em->flush();

        return $school;
    }

    public function rejectSuggestion(User $actor, SchoolSuggestion $suggestion): void
    {
        $this->assertPending($suggestion);
        $suggestion->reject(new \DateTimeImmutable());
        $this->auditChange($actor, SecurityAuditAction::SchoolSuggestionDecided, 'school_suggestion', $suggestion->getId()->toRfc4122(), ['status'], 'rejected');
        $this->em->flush();
    }

    /**
     * MEB codes of schools already in the list (any status); used by the committed MEB list preview.
     *
     * @return array<string, true>
     */
    public function existingMebCodes(): array
    {
        /** @var list<string> $codes */
        $codes = $this->connection->fetchFirstColumn('SELECT meb_code FROM locations WHERE level = ? AND meb_code IS NOT NULL', [LocationLevel::School->value]);

        return array_fill_keys($codes, true);
    }

    /**
     * Imports rows with columns İl, İlçe, Okul adı, Tür, Kademe, MEB kodu.
     * A row whose MEB code already exists updates that school; otherwise the row is added,
     * unless a school with the same name already exists in the same district (then it is updated).
     *
     * @return array{inserted: int, updated: int, errors: list<array{row: int, message: string}>}
     */
    public function import(User $actor, string $path, string $originalName): array
    {
        try {
            $rows = $this->spreadsheet->read($path, $originalName);
        } catch (\InvalidArgumentException $e) {
            throw new SchoolListException($e->getMessage());
        }
        if ([] === $rows) {
            throw new SchoolListException('Dosya boş.');
        }

        $header = array_map(static fn (string $cell): string => SchoolNameKey::of($cell), array_shift($rows));
        $columns = [];
        foreach (SchoolSpreadsheet::HEADERS as $expected) {
            $index = array_search(SchoolNameKey::of($expected), $header, true);
            if (false === $index) {
                throw new SchoolListException(\sprintf('Başlık satırında "%s" sütunu bulunamadı. Beklenen sütunlar: %s.', $expected, implode(', ', SchoolSpreadsheet::HEADERS)));
            }
            $columns[$expected] = $index;
        }

        $inserted = 0;
        $updated = 0;
        $errors = [];
        $seenCodes = [];
        $now = new \DateTimeImmutable();

        /** @var array<string, Location> $provinces */
        $provinces = [];
        foreach ($this->locationsOfLevel(LocationLevel::Province) as $province) {
            $provinces[SchoolNameKey::of($province->getName())] = $province;
        }
        /** @var array<string, Location> $districts */
        $districts = [];
        foreach ($this->locationsOfLevel(LocationLevel::District) as $district) {
            $parent = $district->getParent();
            if ($parent instanceof Location) {
                $districts[$parent->getId()->toRfc4122().'|'.SchoolNameKey::of($district->getName())] = $district;
            }
        }
        /** @var array<string, Location> $byCode */
        $byCode = [];
        /** @var array<string, Location> $byName */
        $byName = [];
        foreach ($this->locationsOfLevel(LocationLevel::School) as $school) {
            if (null !== $school->getMebCode()) {
                $byCode[$school->getMebCode()] = $school;
            }
            $parent = $school->getParent();
            if ($parent instanceof Location) {
                $byName[$parent->getId()->toRfc4122().'|'.SchoolNameKey::of($school->getName())] ??= $school;
            }
        }

        $this->connection->beginTransaction();
        try {
            foreach ($rows as $i => $row) {
                $line = $i + 2;
                $cell = static fn (string $column): string => trim((string) ($row[$columns[$column]] ?? ''));
                if ('' === implode('', array_map(static fn (mixed $v): string => trim((string) $v), $row))) {
                    continue;
                }

                $provinceName = $cell('İl');
                $districtName = $cell('İlçe');
                $schoolName = $cell('Okul adı');
                $typeRaw = $cell('Tür');
                $stageRaw = $cell('Kademe');
                $mebCode = $cell('MEB kodu');

                $problem = null;
                if ('' === $provinceName) {
                    $problem = 'İl boş.';
                } elseif ('' === $districtName) {
                    $problem = 'İlçe boş.';
                } elseif ('' === $schoolName) {
                    $problem = 'Okul adı boş.';
                } elseif (mb_strlen($schoolName) > Location::NAME_MAX || mb_strlen($provinceName) > Location::NAME_MAX || mb_strlen($districtName) > Location::NAME_MAX) {
                    $problem = 'Ad en fazla 150 karakter olabilir.';
                }
                $type = null;
                if (null === $problem && '' !== $typeRaw) {
                    $type = SchoolType::fromInput($typeRaw);
                    if (!$type instanceof SchoolType) {
                        $problem = \sprintf('Tür "%s" geçersiz; Devlet veya Özel olmalı.', mb_substr($typeRaw, 0, 40));
                    }
                }
                $stages = [];
                if (null === $problem) {
                    $parsed = SchoolStage::parseList($stageRaw);
                    if (null === $parsed) {
                        $problem = \sprintf('Kademe "%s" geçersiz; İlkokul, Ortaokul veya Lise olmalı.', mb_substr($stageRaw, 0, 60));
                    } else {
                        $stages = $parsed;
                    }
                }
                if (null === $problem && '' !== $mebCode && 1 !== preg_match('/^[A-Za-z0-9-]{1,32}$/', $mebCode)) {
                    $problem = 'MEB kodu en fazla 32 harf, rakam veya tire olabilir.';
                }
                if (null === $problem && '' !== $mebCode && isset($seenCodes[$mebCode])) {
                    $problem = \sprintf('MEB kodu %s dosyada %d. satırda da var.', $mebCode, $seenCodes[$mebCode]);
                }
                if (null !== $problem) {
                    $errors[] = ['row' => $line, 'message' => $problem];
                    continue;
                }
                if ('' !== $mebCode) {
                    $seenCodes[$mebCode] = $line;
                }

                $province = $provinces[SchoolNameKey::of($provinceName)] ?? null;
                if (!$province instanceof Location) {
                    $province = Location::create(LocationLevel::Province, $provinceName, null, $now);
                    $this->em->persist($province);
                    $provinces[SchoolNameKey::of($provinceName)] = $province;
                }
                $districtKey = $province->getId()->toRfc4122().'|'.SchoolNameKey::of($districtName);
                $district = $districts[$districtKey] ?? null;
                if (!$district instanceof Location) {
                    $district = Location::create(LocationLevel::District, $districtName, $province, $now);
                    $this->em->persist($district);
                    $districts[$districtKey] = $district;
                }

                $nameKey = $district->getId()->toRfc4122().'|'.SchoolNameKey::of($schoolName);
                if ('' !== $mebCode && isset($byCode[$mebCode])) {
                    $school = $byCode[$mebCode];
                    $school->rename($schoolName, $now);
                    $school->moveToDistrict($district, $now);
                    $school->updateSchoolDetails($type ?? $school->getSchoolType(), $mebCode, [] === $stages ? $school->getStages() : $stages, $now);
                    $school->activate($now);
                    ++$updated;
                } elseif ('' === $mebCode && isset($byName[$nameKey])) {
                    $school = $byName[$nameKey];
                    $school->updateSchoolDetails($type ?? $school->getSchoolType(), $school->getMebCode(), [] === $stages ? $school->getStages() : $stages, $now);
                    ++$updated;
                } else {
                    $school = Location::create(LocationLevel::School, $schoolName, $district, $now);
                    $school->updateSchoolDetails($type, '' === $mebCode ? null : $mebCode, $stages, $now);
                    $this->em->persist($school);
                    if ('' !== $mebCode) {
                        $byCode[$mebCode] = $school;
                    }
                    $byName[$nameKey] ??= $school;
                    ++$inserted;
                }

                if (0 === ($inserted + $updated) % 500) {
                    $this->em->flush();
                }
            }

            $this->auditChange($actor, SecurityAuditAction::SchoolListImported, 'school_list', 'import', ['inserted', 'updated', 'errors'], 'imported');
            $this->em->flush();
            $this->connection->commit();
        } catch (\Throwable $e) {
            $this->connection->rollBack();
            throw $e;
        }

        return ['inserted' => $inserted, 'updated' => $updated, 'errors' => $errors];
    }

    /**
     * @return list<Location>
     */
    private function locationsOfLevel(LocationLevel $level): array
    {
        /** @var list<Location> $rows */
        $rows = $this->em->createQueryBuilder()
            ->select('location', 'parent')
            ->from(Location::class, 'location')
            ->leftJoin('location.parent', 'parent')
            ->andWhere('location.level = :level')
            ->setParameter('level', $level)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    private function findSchoolByName(Location $district, string $name): ?Location
    {
        $candidates = $this->em->createQueryBuilder()
            ->select('school')
            ->from(Location::class, 'school')
            ->andWhere('school.parent = :district')
            ->andWhere('school.level = :level')
            ->setParameter('district', $district->getId(), 'uuid')
            ->setParameter('level', LocationLevel::School)
            ->getQuery()
            ->getResult();
        foreach ($candidates as $candidate) {
            if ($candidate instanceof Location && SchoolNameKey::of($candidate->getName()) === SchoolNameKey::of($name)) {
                return $candidate;
            }
        }

        return null;
    }

    private function linkSuggester(SchoolSuggestion $suggestion, Location $school, \DateTimeImmutable $now): void
    {
        $user = $suggestion->getSuggestedBy();
        if (!$user instanceof User) {
            return;
        }

        $student = $this->em->getRepository(StudentProfile::class)->findOneBy(['user' => $user]);
        if ($student instanceof StudentProfile) {
            $student->linkSchoolLocation($school, $now);
        }
        $teacher = $this->em->getRepository(TeacherProfessionalProfile::class)->findOneBy(['user' => $user]);
        if ($teacher instanceof TeacherProfessionalProfile) {
            $teacher->linkSchoolLocation($school, $now);
        }
    }

    private function assertPending(SchoolSuggestion $suggestion): void
    {
        if (!$suggestion->isPending()) {
            throw new SchoolListException('Bu öneri daha önce sonuçlandırılmış.');
        }
    }

    private function requireDistrict(string $districtId): Location
    {
        $district = Uuid::isValid($districtId) ? $this->em->find(Location::class, Uuid::fromString($districtId)) : null;
        if (!$district instanceof Location || LocationLevel::District !== $district->getLevel()) {
            throw new SchoolListException('Geçerli bir ilçe seçin.');
        }

        return $district;
    }

    private function assertMebCodeFree(?string $mebCode, ?Location $current): void
    {
        $code = null === $mebCode ? '' : trim($mebCode);
        if ('' === $code) {
            return;
        }
        $other = $this->em->getRepository(Location::class)->findOneBy(['mebCode' => $code]);
        if ($other instanceof Location && (!$current instanceof Location || !$other->getId()->equals($current->getId()))) {
            throw new SchoolListException(\sprintf('MEB kodu %s başka bir okulda kullanılıyor.', $code));
        }
    }

    private static function validationMessage(\InvalidArgumentException $e): string
    {
        $message = $e->getMessage();
        if (str_contains($message, 'MEB')) {
            return 'MEB kodu en fazla 32 harf, rakam veya tire olabilir.';
        }
        if (str_contains($message, 'name')) {
            return 'Okul adı 1 ile 150 karakter arasında olmalı.';
        }

        return 'Okul bilgileri geçersiz.';
    }

    /**
     * @param list<string> $fields
     */
    private function auditChange(User $actor, SecurityAuditAction $action, string $type, string $id, array $fields, string $source): void
    {
        $this->audit->record(new SecurityAuditContext(
            action: $action,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $actor,
            metadata: [
                'resource_type' => $type,
                'resource_id' => $id,
                'changed_fields' => $fields,
                'source' => $source,
            ],
        ), false);
    }
}
