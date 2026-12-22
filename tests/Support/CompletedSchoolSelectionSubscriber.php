<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\User;
use Doctrine\DBAL\Connection;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Test-only fixture step. Tests written before Görev 78 create students and teachers that finished
 * the older setup without a school from the list. Before each request, the signed-in user of such a
 * fixture is linked to a fixture school, so those tests keep checking their own pages.
 *
 * Users whose e-mail starts with "g78b_" or "browser-student-first" / "browser-teacher-first" are
 * left untouched; the Görev 78 tests use them to check the first-login redirect itself.
 * Registered only in the test environment (config/services.yaml, when@test).
 */
final class CompletedSchoolSelectionSubscriber implements EventSubscriberInterface
{
    private const PROVINCE = 'Test Hazirlik Ili';
    private const DISTRICT = 'Test Hazirlik Ilcesi';
    private const SCHOOL = 'Test Hazirlik Okulu';

    public function __construct(
        private readonly Connection $connection,
        private readonly TokenStorageInterface $tokenStorage,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onKernelRequest', 1]];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $user = $this->tokenStorage->getToken()?->getUser();
        if (!$user instanceof User) {
            return;
        }
        $email = $user->getUserIdentifier();
        if (str_starts_with($email, 'g78b_') || str_starts_with($email, 'browser-student-first') || str_starts_with($email, 'browser-teacher-first')) {
            return;
        }

        $userId = $user->getId()->toBinary();
        $roles = $user->getRoles();
        $path = $event->getRequest()->getPathInfo();

        if (\in_array('ROLE_STUDENT', $roles, true)) {
            $needs = (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM student_profiles WHERE user_id = ? AND onboarding_completed_at IS NOT NULL AND school_location_id IS NULL',
                [$userId],
            );
            if ($needs > 0 && 0 === (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM school_suggestions WHERE suggested_by_user_id = ? AND status <> 'reddedildi'",
                [$userId],
            )) {
                $this->connection->executeStatement(
                    'UPDATE student_profiles SET school_location_id = ? WHERE user_id = ? AND school_location_id IS NULL',
                    [$this->schoolId(), $userId],
                );
            }
        }

        $teacher = \in_array('ROLE_TEACHER', $roles, true)
            || \in_array('ROLE_EXPERT_TEACHER', $roles, true)
            || \in_array('ROLE_HEAD_TEACHER', $roles, true);
        if (!$teacher || str_starts_with($path, '/ogretmen/profil')) {
            return;
        }
        if (!str_starts_with($path, '/ogretmen') && '/calisma-alani' !== $path && !str_starts_with($path, '/calisma-alani/')) {
            return;
        }

        $profile = $this->connection->fetchAssociative(
            'SELECT id, school_location_id, teaching_kind FROM teacher_professional_profiles WHERE user_id = ?',
            [$userId],
        );
        if (false === $profile) {
            $subjectId = $this->connection->fetchOne("SELECT id FROM subjects WHERE status = 'active' ORDER BY name LIMIT 1");
            if (!\is_string($subjectId) || '' === $subjectId) {
                return;
            }
            $this->connection->executeStatement(
                "INSERT INTO teacher_professional_profiles (id, user_id, subject_id, grade_levels, created_at, updated_at, school_location_id, teaching_kind)
                 VALUES (UNHEX(REPLACE(UUID(), '-', '')), ?, ?, '[5]', NOW(), NOW(), ?, 'brans')",
                [$userId, $subjectId, $this->schoolId()],
            );

            return;
        }

        if (null === $profile['school_location_id'] || null === $profile['teaching_kind']) {
            $this->connection->executeStatement(
                "UPDATE teacher_professional_profiles
                 SET school_location_id = COALESCE(school_location_id, ?), teaching_kind = COALESCE(teaching_kind, 'brans')
                 WHERE user_id = ?",
                [$this->schoolId(), $userId],
            );
        }
    }

    private function schoolId(): string
    {
        $id = $this->connection->fetchOne(
            "SELECT id FROM locations WHERE level = 'school' AND name = ? LIMIT 1",
            [self::SCHOOL],
        );
        if (\is_string($id) && '' !== $id) {
            return $id;
        }

        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $province = $this->location(self::PROVINCE, 'province', null, $now);
        $district = $this->location(self::DISTRICT, 'district', $province, $now);

        return $this->location(self::SCHOOL, 'school', $district, $now);
    }

    private function location(string $name, string $level, ?string $parent, string $now): string
    {
        $id = $this->connection->fetchOne(
            'SELECT id FROM locations WHERE level = ? AND name = ? LIMIT 1',
            [$level, $name],
        );
        if (\is_string($id) && '' !== $id) {
            return $id;
        }
        $id = hex2bin(str_replace('-', '', \Symfony\Component\Uid\Uuid::v7()->toRfc4122()));
        $this->connection->executeStatement(
            'INSERT INTO locations (id, parent_id, level, name, active, created_at, updated_at) VALUES (?, ?, ?, ?, 1, ?, ?)',
            [$id, $parent, $level, $name, $now, $now],
        );

        return (string) $id;
    }
}
