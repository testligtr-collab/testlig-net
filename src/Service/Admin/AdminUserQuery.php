<?php

declare(strict_types=1);

namespace App\Service\Admin;

use App\Dto\AdminPagedResult;
use App\Dto\AdminUserDetailView;
use App\Dto\AdminUserListItemView;
use App\Dto\AdminUserListSummary;
use App\Entity\User;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Exception\CommerceException;
use App\Security\AdminAuthorization;
use App\Service\FreshUserLoader;
use App\Service\PrivilegedUserActorGuard;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Allowlisted, paginated user queries for the admin identity panel.
 *
 * @phpstan-type UserFilters array{
 *     q?: ?string,
 *     status?: ?string,
 *     role?: ?string,
 *     verified?: ?string,
 *     page?: int,
 *     page_size?: int
 * }
 */
final class AdminUserQuery
{
    private const ALLOWED_FILTER_KEYS = [
        'q',
        'status',
        'role',
        'verified',
        'page',
        'page_size',
    ];

    public function __construct(
        private readonly AdminActorGuard $actorGuard,
        private readonly AdminAuthorization $adminAuthorization,
        private readonly PrivilegedUserActorGuard $privilegedGuard,
        private readonly FreshUserLoader $freshUsers,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * @param array<string, mixed> $rawFilters
     *
     * @return AdminPagedResult<AdminUserListItemView>
     */
    public function listUsers(Uuid $actorId, array $rawFilters = []): AdminPagedResult
    {
        $this->actorGuard->requireUsersView($actorId);
        $filters = $this->normalizeFilters($rawFilters);
        $page = AdminPagination::normalizePage((int) ($filters['page'] ?? 1));
        $pageSize = AdminPagination::normalizePageSize((int) ($filters['page_size'] ?? AdminPagination::DEFAULT_PAGE_SIZE));

        $qb = $this->em->createQueryBuilder()
            ->select('u')
            ->from(User::class, 'u');

        if (isset($filters['q']) && \is_string($filters['q']) && '' !== $filters['q']) {
            try {
                $term = AdminLikeEscape::normalizeSearch($filters['q']);
            } catch (\InvalidArgumentException $e) {
                throw CommerceException::invalidInput('Search query is too long.');
            }
            if (null !== $term) {
                $pattern = AdminLikeEscape::containsPattern($term);
                $qb->andWhere(
                    "(u.firstName LIKE :q ESCAPE '!' OR u.lastName LIKE :q ESCAPE '!' OR u.email LIKE :q ESCAPE '!' OR u.normalizedEmail LIKE :q ESCAPE '!')",
                )->setParameter('q', $pattern);
            }
        }

        if (isset($filters['status']) && \is_string($filters['status']) && '' !== $filters['status']) {
            $status = UserStatus::tryFrom($filters['status']);
            if (!$status instanceof UserStatus) {
                throw CommerceException::invalidInput('Invalid user status filter.');
            }
            $qb->andWhere('u.status = :status')->setParameter('status', $status);
        }

        if (isset($filters['role']) && \is_string($filters['role']) && '' !== $filters['role']) {
            $role = UserRole::tryFrom($filters['role']);
            if (!$role instanceof UserRole) {
                throw CommerceException::invalidInput('Invalid user role filter.');
            }
            if (UserRole::User === $role) {
                // ROLE_USER is implicit; match users with empty stored global_roles.
                $qb->andWhere('u.globalRoles = :emptyRoles')->setParameter('emptyRoles', []);
            } else {
                $qb->andWhere('u.globalRoles LIKE :roleLike')
                    ->setParameter('roleLike', '%"'.$role->value.'"%');
            }
        }

        if (\array_key_exists('verified', $filters) && null !== $filters['verified'] && '' !== $filters['verified']) {
            $verified = $this->parseBoolFilter($filters['verified']);
            if ($verified) {
                $qb->andWhere('u.emailVerifiedAt IS NOT NULL');
            } else {
                $qb->andWhere('u.emailVerifiedAt IS NULL');
            }
        }

        $countQb = clone $qb;
        $total = (int) $countQb
            ->resetDQLPart('select')
            ->resetDQLPart('orderBy')
            ->select('COUNT(u.id)')
            ->getQuery()
            ->getSingleScalarResult();

        /** @var list<User> $rows */
        $rows = $qb
            ->orderBy('u.createdAt', 'DESC')
            ->addOrderBy('u.id', 'ASC')
            ->setFirstResult(AdminPagination::offset($page, $pageSize))
            ->setMaxResults($pageSize)
            ->getQuery()
            ->getResult();

        $affiliations = $this->affiliationsFor($rows);
        $items = [];
        foreach ($rows as $user) {
            $items[] = $this->toListItem($user, $affiliations[$user->getId()->toRfc4122()] ?? '');
        }

        return new AdminPagedResult($items, $page, $pageSize, $total);
    }

    public function summary(Uuid $actorId): AdminUserListSummary
    {
        $this->actorGuard->requireUsersView($actorId);

        $result = $this->em->createQueryBuilder()
            ->select('COUNT(u.id) AS total')
            ->addSelect('SUM(CASE WHEN u.status = :active THEN 1 ELSE 0 END) AS activeCount')
            ->addSelect('SUM(CASE WHEN u.status = :pending THEN 1 ELSE 0 END) AS pendingCount')
            ->addSelect('SUM(CASE WHEN u.status = :suspended THEN 1 ELSE 0 END) AS suspendedCount')
            ->addSelect('SUM(CASE WHEN u.status = :archived THEN 1 ELSE 0 END) AS archivedCount')
            ->addSelect('SUM(CASE WHEN u.globalRoles LIKE :studentRole THEN 1 ELSE 0 END) AS studentCount')
            ->addSelect('SUM(CASE WHEN u.globalRoles LIKE :parentRole THEN 1 ELSE 0 END) AS parentCount')
            ->addSelect('SUM(CASE WHEN u.globalRoles LIKE :teacherRole OR u.globalRoles LIKE :expertRole OR u.globalRoles LIKE :headRole THEN 1 ELSE 0 END) AS teacherCount')
            ->addSelect('SUM(CASE WHEN u.createdAt >= :weekStart THEN 1 ELSE 0 END) AS weekCount')
            ->from(User::class, 'u')
            ->setParameter('active', UserStatus::Active)
            ->setParameter('pending', UserStatus::PendingVerification)
            ->setParameter('suspended', UserStatus::Suspended)
            ->setParameter('archived', UserStatus::Archived)
            ->setParameter('studentRole', '%"'.UserRole::Student->value.'"%')
            ->setParameter('parentRole', '%"'.UserRole::Parent->value.'"%')
            ->setParameter('teacherRole', '%"'.UserRole::Teacher->value.'"%')
            ->setParameter('expertRole', '%"'.UserRole::ExpertTeacher->value.'"%')
            ->setParameter('headRole', '%"'.UserRole::HeadTeacher->value.'"%')
            ->setParameter('weekStart', new \DateTimeImmutable('-7 days'))
            ->getQuery()
            ->getSingleResult();
        if (!\is_array($result)) {
            throw new \RuntimeException('User summary query did not return a row.');
        }

        return new AdminUserListSummary(
            $this->countValue($result['total'] ?? 0),
            $this->countValue($result['activeCount'] ?? 0),
            $this->countValue($result['pendingCount'] ?? 0),
            $this->countValue($result['suspendedCount'] ?? 0),
            $this->countValue($result['studentCount'] ?? 0),
            $this->countValue($result['parentCount'] ?? 0),
            $this->countValue($result['teacherCount'] ?? 0),
            $this->countValue($result['weekCount'] ?? 0),
            $this->countValue($result['archivedCount'] ?? 0),
        );
    }

    public function getDetail(Uuid $actorId, Uuid $userId): AdminUserDetailView
    {
        $actor = $this->actorGuard->requireUsersView($actorId);

        return $this->em->wrapInTransaction(function () use ($actor, $actorId, $userId): AdminUserDetailView {
            $target = $this->freshUsers->findFreshLockedUser($userId, LockMode::PESSIMISTIC_READ);
            if (!$target instanceof User) {
                throw CommerceException::notFound();
            }

            $canManageGate = $this->adminAuthorization->canManageUsers($actor);
            $isSelf = $actorId->equals($userId);
            $isProtectedSa = $this->privilegedGuard->isSuperAdmin($target);
            $plainAdminBlocked = $this->privilegedGuard->isPlainAdmin($actor)
                && $this->privilegedGuard->isAdmin($target);

            $canMutate = $canManageGate && !$isSelf && !$isProtectedSa && !$plainAdminBlocked;

            $assignable = [];
            if ($canMutate) {
                foreach (UserRole::cases() as $role) {
                    if (UserRole::User === $role || UserRole::SuperAdmin === $role) {
                        continue;
                    }
                    if ($this->privilegedGuard->isPlainAdmin($actor) && UserRole::Admin === $role) {
                        continue;
                    }
                    $assignable[] = $role->value;
                }
            }

            return new AdminUserDetailView(
                id: $target->getId(),
                shortRef: AdminShortRef::fromUuid($target->getId()),
                firstName: $target->getFirstName(),
                lastName: $target->getLastName(),
                email: $target->getEmail(),
                status: $target->getStatus(),
                globalRoles: $target->getRoles(),
                emailVerified: null !== $target->getEmailVerifiedAt(),
                createdAt: $target->getCreatedAt(),
                canManageRoles: $canMutate,
                canManageStatus: $canMutate,
                allowedStatusTargets: $canMutate ? $target->getStatus()->allowedTransitions() : [],
                assignableRoleValues: $assignable,
                isProtectedSuperAdmin: $isProtectedSa,
                isSelf: $isSelf,
            );
        });
    }

    private function toListItem(User $user, string $affiliation = ''): AdminUserListItemView
    {
        return new AdminUserListItemView(
            id: $user->getId(),
            shortRef: AdminShortRef::fromUuid($user->getId()),
            firstName: $user->getFirstName(),
            lastName: $user->getLastName(),
            email: $user->getEmail(),
            status: $user->getStatus(),
            globalRoles: $user->getRoles(),
            emailVerified: null !== $user->getEmailVerifiedAt(),
            createdAt: $user->getCreatedAt(),
            lastLoginAt: $user->getLastLoginAt(),
            affiliation: $affiliation,
        );
    }

    /**
     * @param list<User> $users
     *
     * @return array<string, string>
     */
    private function affiliationsFor(array $users): array
    {
        if ([] === $users) {
            return [];
        }
        $ids = array_map(static fn (User $user): Uuid => $user->getId(), $users);
        $labels = [];

        $memberships = $this->em->createQueryBuilder()
            ->select('IDENTITY(m.user) AS userId', 'i.name AS institutionName', 'm.role AS role')
            ->from(\App\Entity\InstitutionMembership::class, 'm')
            ->join('m.institution', 'i')
            ->andWhere('m.user IN (:ids)')
            ->andWhere('m.status = :activeMembership')
            ->setParameter('ids', array_map(static fn (Uuid $id): string => $id->toBinary(), $ids), \Doctrine\DBAL\ArrayParameterType::STRING)
            ->setParameter('activeMembership', \App\Enum\InstitutionMembershipStatus::Active)
            ->getQuery()
            ->getArrayResult();
        foreach ($memberships as $membership) {
            $key = $this->uuidKey($membership['userId']);
            $labels[$key][] = (string) $membership['institutionName'];
        }

        $enrollments = $this->em->createQueryBuilder()
            ->select('IDENTITY(m.user) AS userId', 'c.name AS classroomName')
            ->from(\App\Entity\ClassroomStudentEnrollment::class, 'e')
            ->join('e.studentMembership', 'm')
            ->join('e.classroom', 'c')
            ->andWhere('m.user IN (:ids)')
            ->andWhere('e.status = :activeEnrollment')
            ->setParameter('ids', array_map(static fn (Uuid $id): string => $id->toBinary(), $ids), \Doctrine\DBAL\ArrayParameterType::STRING)
            ->setParameter('activeEnrollment', \App\Enum\StudentEnrollmentStatus::Active)
            ->getQuery()
            ->getArrayResult();
        foreach ($enrollments as $enrollment) {
            $key = $this->uuidKey($enrollment['userId']);
            array_unshift($labels[$key], (string) $enrollment['classroomName']);
        }

        $children = $this->em->createQueryBuilder()
            ->select('IDENTITY(l.parent) AS parentId', 'COUNT(l.id) AS childCount')
            ->from(\App\Entity\ParentStudentLink::class, 'l')
            ->andWhere('l.parent IN (:ids)')
            ->andWhere('l.status = :activeLink')
            ->setParameter('ids', array_map(static fn (Uuid $id): string => $id->toBinary(), $ids), \Doctrine\DBAL\ArrayParameterType::STRING)
            ->setParameter('activeLink', \App\Enum\ParentStudentLinkStatus::Verified)
            ->groupBy('l.parent')
            ->getQuery()
            ->getArrayResult();
        foreach ($children as $child) {
            $key = $this->uuidKey($child['parentId']);
            $count = (int) $child['childCount'];
            if ($count > 0) {
                $labels[$key][] = $count.' çocuk';
            }
        }

        $result = [];
        foreach ($labels as $key => $parts) {
            $result[$key] = implode(' · ', array_values(array_unique($parts)));
        }

        return $result;
    }

    private function uuidKey(mixed $id): string
    {
        if ($id instanceof Uuid) {
            return $id->toRfc4122();
        }
        $value = (string) $id;
        if (16 === \strlen($value)) {
            return Uuid::fromBinary($value)->toRfc4122();
        }
        if (32 === \strlen($value) && ctype_xdigit($value)) {
            return Uuid::fromString($value)->toRfc4122();
        }

        return $value;
    }

    /**
     * Active, verified accounts that can be chosen as an institution's first owner.
     * The caller must already hold institution-create permission; this method checks it again.
     *
     * @return list<array{id: string, name: string, email: string}>
     */
    public function searchInstitutionOwnerCandidates(Uuid $actorId, string $rawQuery): array
    {
        $this->actorGuard->requireInstitutionsCreate($actorId);
        try {
            $term = AdminLikeEscape::normalizeSearch($rawQuery);
        } catch (\InvalidArgumentException) {
            throw CommerceException::invalidInput('Search query is too long.');
        }
        if (null === $term || mb_strlen($term) < 2) {
            return [];
        }

        /** @var list<array{id: Uuid|string, firstName: string, lastName: string, email: string}> $rows */
        $rows = $this->em->createQueryBuilder()
            ->select('u.id AS id, u.firstName AS firstName, u.lastName AS lastName, u.email AS email')
            ->from(User::class, 'u')
            ->andWhere('u.status = :status')
            ->andWhere('u.emailVerifiedAt IS NOT NULL')
            ->andWhere("(u.firstName LIKE :q ESCAPE '!' OR u.lastName LIKE :q ESCAPE '!' OR u.email LIKE :q ESCAPE '!' OR u.normalizedEmail LIKE :q ESCAPE '!')")
            ->setParameter('status', UserStatus::Active)
            ->setParameter('q', AdminLikeEscape::containsPattern($term))
            ->orderBy('u.lastName', 'ASC')
            ->addOrderBy('u.firstName', 'ASC')
            ->addOrderBy('u.id', 'ASC')
            ->setMaxResults(8)
            ->getQuery()
            ->getArrayResult();

        $results = [];
        foreach ($rows as $row) {
            $id = $row['id'];
            $results[] = [
                'id' => $id instanceof Uuid ? $id->toRfc4122() : (string) $id,
                'name' => trim($row['firstName'].' '.$row['lastName']),
                'email' => $row['email'],
            ];
        }

        return $results;
    }

    /**
     * @param array<string, mixed> $raw
     *
     * @return array<string, mixed>
     */
    private function normalizeFilters(array $raw): array
    {
        $out = [];
        foreach ($raw as $key => $value) {
            if (!\in_array($key, self::ALLOWED_FILTER_KEYS, true)) {
                continue;
            }
            $out[$key] = $value;
        }

        return $out;
    }

    private function countValue(mixed $value): int
    {
        if (\is_int($value)) {
            return $value;
        }
        if (\is_float($value) || (\is_string($value) && is_numeric($value))) {
            return (int) $value;
        }

        return 0;
    }

    private function parseBoolFilter(mixed $value): bool
    {
        if (\is_bool($value)) {
            return $value;
        }
        if (!\is_string($value) && !\is_int($value)) {
            throw CommerceException::invalidInput('Invalid verified filter.');
        }
        $normalized = strtolower(trim((string) $value));
        if (\in_array($normalized, ['1', 'true', 'yes'], true)) {
            return true;
        }
        if (\in_array($normalized, ['0', 'false', 'no'], true)) {
            return false;
        }

        throw CommerceException::invalidInput('Invalid verified filter.');
    }
}
