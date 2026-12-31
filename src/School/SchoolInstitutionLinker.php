<?php

declare(strict_types=1);

namespace App\School;

use App\Dto\SecurityAuditContext;
use App\Entity\Institution;
use App\Entity\Location;
use App\Entity\User;
use App\Enum\InstitutionType;
use App\Enum\LocationLevel;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Service\SecurityAuditRecorder;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Okul listesindeki okul kaydı ile paket alan kurumu bire bir bağlar (31.12.2026).
 *
 * Bağlantı yalnız bir eşleşmedir: üyelik oluşturmaz, silmez. Kişisel öğretmen çalışma alanları bağlanamaz.
 */
final class SchoolInstitutionLinker
{
    private const SEARCH_LIMIT = 12;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Connection $connection,
        private readonly SecurityAuditRecorder $audit,
    ) {
    }

    public function link(User $actor, Location $school, Institution $institution): void
    {
        if (LocationLevel::School !== $school->getLevel()) {
            throw new SchoolInstitutionLinkException('Yalnız okul kayıtları bir kuruma bağlanabilir.');
        }
        if (InstitutionType::Personal === $institution->getType()) {
            throw new SchoolInstitutionLinkException('Öğretmenin kişisel çalışma alanı bir okula bağlanamaz.');
        }
        $current = $institution->getSchoolLocation();
        if ($current instanceof Location) {
            if ($current->getId()->equals($school->getId())) {
                return;
            }
            throw new SchoolInstitutionLinkException(\sprintf('Bu kurum zaten “%s” okuluna bağlı. Önce o bağlantıyı kaldır.', $current->getName()));
        }
        $other = $this->institutionFor($school);
        if ($other instanceof Institution) {
            throw new SchoolInstitutionLinkException(\sprintf('Bu okul zaten “%s” kurumuna bağlı.', $other->getName()));
        }

        $institution->linkSchoolLocation($school, new \DateTimeImmutable());
        $this->record($actor, $institution, $school, 'institution_linked');
        $this->em->flush();
    }

    public function unlink(User $actor, Institution $institution): void
    {
        $school = $institution->getSchoolLocation();
        if (!$school instanceof Location) {
            return;
        }
        $institution->linkSchoolLocation(null, new \DateTimeImmutable());
        $this->record($actor, $institution, $school, 'institution_unlinked');
        $this->em->flush();
    }

    public function institutionFor(Location $school): ?Institution
    {
        $found = $this->em->getRepository(Institution::class)->findOneBy(['schoolLocation' => $school]);

        return $found instanceof Institution ? $found : null;
    }

    /**
     * Okul listesi satırları için bağlı kurum ve (bağlı değilse) ad eşleşmesiyle öneri.
     *
     * @param list<string> $schoolIds RFC 4122
     *
     * @return array<string, array{linked: array{id: string, name: string}|null, suggestion: array{id: string, name: string}|null}>
     */
    public function rowStates(array $schoolIds): array
    {
        $out = [];
        foreach ($schoolIds as $id) {
            $out[$id] = ['linked' => null, 'suggestion' => null];
        }
        if ([] === $schoolIds) {
            return $out;
        }
        $binary = array_map(static fn (string $id): string => Uuid::fromString($id)->toBinary(), $schoolIds);

        $linked = $this->connection->fetchAllAssociative(
            'SELECT i.id, i.name, i.school_location_id AS school_id FROM institutions i WHERE i.school_location_id IN (:ids)',
            ['ids' => $binary],
            ['ids' => ArrayParameterType::BINARY],
        );
        foreach ($linked as $row) {
            $sid = Uuid::fromBinary((string) $row['school_id'])->toRfc4122();
            if (!isset($out[$sid])) {
                continue;
            }
            $out[$sid] = ['linked' => ['id' => Uuid::fromBinary((string) $row['id'])->toRfc4122(), 'name' => (string) $row['name']], 'suggestion' => null];
        }

        $suggested = $this->connection->fetchAllAssociative(
            'SELECT s.id AS school_id, i.id, i.name FROM locations s'
            .' JOIN institutions i ON i.name = s.name AND i.school_location_id IS NULL AND i.type <> :personal'
            .' WHERE s.id IN (:ids) ORDER BY i.created_at ASC',
            ['ids' => $binary, 'personal' => InstitutionType::Personal->value],
            ['ids' => ArrayParameterType::BINARY],
        );
        foreach ($suggested as $row) {
            $sid = Uuid::fromBinary((string) $row['school_id'])->toRfc4122();
            if (isset($out[$sid]) && null === $out[$sid]['linked'] && null === $out[$sid]['suggestion']) {
                $out[$sid] = ['linked' => null, 'suggestion' => ['id' => Uuid::fromBinary((string) $row['id'])->toRfc4122(), 'name' => (string) $row['name']]];
            }
        }

        return $out;
    }

    /**
     * Okula bağlanabilecek kurumlar: ada göre arama; başka okula bağlı olanlar işaretli döner.
     *
     * @return list<array{id: string, name: string, type: string, status: string, linked_school: string|null}>
     */
    public function searchInstitutions(string $query): array
    {
        $query = trim(mb_substr($query, 0, 100));
        if ('' === $query) {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT i.id, i.name, i.type, i.status, s.name AS school_name FROM institutions i'
            .' LEFT JOIN locations s ON s.id = i.school_location_id'
            .' WHERE i.type <> :personal AND i.name LIKE :q ORDER BY i.name ASC LIMIT '.self::SEARCH_LIMIT,
            ['personal' => InstitutionType::Personal->value, 'q' => '%'.addcslashes($query, '%_\\').'%'],
        );

        return array_map(static fn (array $row): array => [
            'id' => Uuid::fromBinary((string) $row['id'])->toRfc4122(),
            'name' => (string) $row['name'],
            'type' => InstitutionType::tryFrom((string) $row['type'])?->label() ?? (string) $row['type'],
            'status' => (string) $row['status'],
            'linked_school' => null !== $row['school_name'] ? (string) $row['school_name'] : null,
        ], $rows);
    }

    /**
     * Kuruma bağlanabilecek okullar: ad veya MEB koduyla arama; başka kuruma bağlı olanlar işaretli döner.
     *
     * @return list<array{id: string, name: string, place: string, meb_code: string|null, linked_institution: string|null}>
     */
    public function searchSchools(string $query): array
    {
        $query = trim(mb_substr($query, 0, 100));
        if ('' === $query) {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT s.id, s.name, s.meb_code, d.name AS district, p.name AS province, i.name AS institution_name FROM locations s'
            .' JOIN locations d ON d.id = s.parent_id JOIN locations p ON p.id = d.parent_id'
            .' LEFT JOIN institutions i ON i.school_location_id = s.id'
            ." WHERE s.level = 'school' AND (s.name LIKE :q OR s.meb_code LIKE :q)"
            .' ORDER BY s.active DESC, s.name ASC LIMIT '.self::SEARCH_LIMIT,
            ['q' => '%'.addcslashes($query, '%_\\').'%'],
        );

        return array_map(static fn (array $row): array => [
            'id' => Uuid::fromBinary((string) $row['id'])->toRfc4122(),
            'name' => (string) $row['name'],
            'place' => $row['province'].' · '.$row['district'],
            'meb_code' => null !== $row['meb_code'] ? (string) $row['meb_code'] : null,
            'linked_institution' => null !== $row['institution_name'] ? (string) $row['institution_name'] : null,
        ], $rows);
    }

    /**
     * Ad eşleşmesiyle öneriler (kurum detayı için): kurumla aynı adlı, henüz bağlı olmayan okullar.
     *
     * @return list<array{id: string, name: string, place: string}>
     */
    public function schoolSuggestionsFor(Institution $institution): array
    {
        if ($institution->getSchoolLocation() instanceof Location || InstitutionType::Personal === $institution->getType()) {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT s.id, s.name, d.name AS district, p.name AS province FROM locations s'
            .' JOIN locations d ON d.id = s.parent_id JOIN locations p ON p.id = d.parent_id'
            ." WHERE s.level = 'school' AND s.name = :name"
            .' AND NOT EXISTS (SELECT 1 FROM institutions i WHERE i.school_location_id = s.id) ORDER BY p.name, d.name LIMIT 3',
            ['name' => $institution->getName()],
        );

        return array_map(static fn (array $row): array => [
            'id' => Uuid::fromBinary((string) $row['id'])->toRfc4122(),
            'name' => (string) $row['name'],
            'place' => $row['province'].' · '.$row['district'],
        ], $rows);
    }

    /**
     * Bu okulu kayıtta seçmiş üyeler ve bunlardan kurumda etkin üyeliği olmayanlar.
     *
     * @return array{students: int, teachers: int, outside: int}
     */
    public function memberStats(Location $school, Institution $institution): array
    {
        $params = ['school' => $school->getId()->toBinary(), 'inst' => $institution->getId()->toBinary()];
        $outside = 'NOT EXISTS (SELECT 1 FROM institution_memberships m WHERE m.user_id = x.user_id AND m.institution_id = :inst AND m.status = \'active\')';

        return [
            'students' => (int) $this->connection->fetchOne('SELECT COUNT(*) FROM student_profiles x WHERE x.school_location_id = :school', $params),
            'teachers' => (int) $this->connection->fetchOne('SELECT COUNT(*) FROM teacher_professional_profiles x WHERE x.school_location_id = :school', $params),
            'outside' => (int) $this->connection->fetchOne('SELECT COUNT(*) FROM student_profiles x WHERE x.school_location_id = :school AND '.$outside, $params)
                + (int) $this->connection->fetchOne('SELECT COUNT(*) FROM teacher_professional_profiles x WHERE x.school_location_id = :school AND '.$outside, $params),
        ];
    }

    private function record(User $actor, Institution $institution, Location $school, string $source): void
    {
        $this->audit->record(new SecurityAuditContext(
            action: SecurityAuditAction::SchoolListChanged,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $actor,
            metadata: [
                'resource_type' => 'school',
                'resource_id' => $school->getId()->toRfc4122(),
                'changed_fields' => ['institution'],
                'source' => $source,
                'institution_id' => $institution->getId()->toRfc4122(),
            ],
        ), false);
    }
}
