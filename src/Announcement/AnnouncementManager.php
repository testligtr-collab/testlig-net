<?php

declare(strict_types=1);

namespace App\Announcement;

use App\Dto\SecurityAuditContext;
use App\Entity\Announcement;
use App\Entity\Classroom;
use App\Entity\ClassroomStudentEnrollment;
use App\Entity\ClassroomTeacherAssignment;
use App\Entity\Institution;
use App\Entity\InstitutionMembership;
use App\Entity\User;
use App\Enum\AnnouncementAudience;
use App\Enum\ClassroomStatus;
use App\Enum\InstitutionMembershipRole;
use App\Enum\InstitutionMembershipStatus;
use App\Enum\InstitutionStatus;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Enum\StudentEnrollmentStatus;
use App\Enum\TeacherAssignmentStatus;
use App\Service\InvitationCodeDigestHasher;
use App\Service\SecurityAuditRecorder;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * M25 duyurular: institution leadership publishes; students and teachers of that
 * institution (or of one classroom) read them until they expire or are archived.
 */
final class AnnouncementManager
{
    public const READER_LIMIT = 20;
    /** Notification fan-out stops at this many recipients per announcement. */
    public const RECIPIENT_LIMIT = 3000;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly InvitationCodeDigestHasher $hasher,
        private readonly SecurityAuditRecorder $audit,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @return list<array{reference: string, name: string}>
     */
    public function classroomChoices(Institution $institution): array
    {
        $out = [];
        foreach ($this->activeClassrooms($institution) as $classroom) {
            $out[] = ['reference' => $this->hasher->workspaceReference('classroom', $classroom->getId()), 'name' => $classroom->getName()];
        }

        return $out;
    }

    public function publish(User $author, Institution $institution, string $classroomReference, string $audience, string $title, string $body, int $days): Announcement
    {
        $audienceCase = AnnouncementAudience::tryFrom($audience) ?? throw new AnnouncementException('Duyurunun kime gideceğini seç.');
        $title = trim((string) preg_replace('/\s+/u', ' ', $title));
        $body = trim(str_replace("\r\n", "\n", $body));
        if ('' === $title || mb_strlen($title) > Announcement::TITLE_MAX || '' === $body || mb_strlen($body) > Announcement::BODY_MAX) {
            throw new AnnouncementException(\sprintf('Başlık en fazla %d, metin en fazla %d karakter olabilir ve boş olamaz.', Announcement::TITLE_MAX, Announcement::BODY_MAX));
        }
        if (1 === preg_match('/[<>]/', $title.$body)) {
            throw new AnnouncementException('Duyuru < veya > karakteri içeremez.');
        }
        $classroom = null;
        if ('' !== $classroomReference) {
            foreach ($this->activeClassrooms($institution) as $candidate) {
                if (hash_equals($this->hasher->workspaceReference('classroom', $candidate->getId()), strtolower($classroomReference))) {
                    $classroom = $candidate;
                    break;
                }
            }
            if (null === $classroom) {
                throw new AnnouncementException('Sınıf bulunamadı.');
            }
        }
        $days = max(1, min(180, $days));
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $announcement = Announcement::publish($institution, $classroom, $author, $audienceCase, $title, $body, $now, $now->modify('+'.$days.' days'));
        $this->entityManager->persist($announcement);
        $this->audit->record(new SecurityAuditContext(
            action: SecurityAuditAction::AnnouncementPublished,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $author,
            metadata: [
                'source' => 'announcement_manager',
                'reason_code' => 'announcement_publish',
                'institution_id' => $institution->getId()->toRfc4122(),
                'classroom_id' => $classroom?->getId()->toRfc4122(),
            ],
            captureRequestHashes: false,
        ), false);
        $this->entityManager->flush();

        return $announcement;
    }

    /**
     * @return list<array{announcement: Announcement, reference: string}>
     */
    public function forInstitution(Institution $institution): array
    {
        /** @var list<Announcement> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('a', 'c')
            ->from(Announcement::class, 'a')
            ->leftJoin('a.classroom', 'c')
            ->andWhere('a.institution = :i')->setParameter('i', $institution->getId(), 'uuid')
            ->orderBy('a.createdAt', 'DESC')
            ->setMaxResults(100)
            ->getQuery()
            ->getResult();

        return array_map(fn (Announcement $a): array => ['announcement' => $a, 'reference' => $this->hasher->workspaceReference('announcement', $a->getId())], $rows);
    }

    public function archive(User $actor, Institution $institution, string $reference): void
    {
        foreach ($this->forInstitution($institution) as $row) {
            if (hash_equals($row['reference'], strtolower($reference))) {
                $row['announcement']->archive(\DateTimeImmutable::createFromInterface($this->clock->now()));
                $this->entityManager->flush();

                return;
            }
        }
        throw new AnnouncementException('Duyuru bulunamadı.');
    }

    /**
     * Active announcements the user may read, newest first.
     *
     * @return list<Announcement>
     */
    public function forReader(User $user): array
    {
        /** @var list<InstitutionMembership> $memberships */
        $memberships = $this->entityManager->createQueryBuilder()
            ->select('m', 'i')
            ->from(InstitutionMembership::class, 'm')
            ->innerJoin('m.institution', 'i')
            ->andWhere('m.user = :u')->setParameter('u', $user->getId(), 'uuid')
            ->andWhere('m.status = :active')->setParameter('active', InstitutionMembershipStatus::Active)
            ->andWhere('i.status = :ia')->setParameter('ia', InstitutionStatus::Active)
            ->getQuery()
            ->getResult();
        if ([] === $memberships) {
            return [];
        }
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $visible = [];
        foreach ($memberships as $membership) {
            $role = $membership->getRole();
            $isStudent = InstitutionMembershipRole::Student === $role;
            $isTeacher = InstitutionMembershipRole::Teacher === $role;
            $isLeader = \in_array($role, [InstitutionMembershipRole::Owner, InstitutionMembershipRole::Manager], true);
            if (!$isStudent && !$isTeacher && !$isLeader) {
                continue;
            }
            $classroomIds = $isStudent ? $this->studentClassroomIds($membership) : ($isTeacher ? $this->teacherClassroomIds($membership) : null);
            /** @var list<Announcement> $rows */
            $rows = $this->entityManager->createQueryBuilder()
                ->select('a', 'c')
                ->from(Announcement::class, 'a')
                ->leftJoin('a.classroom', 'c')
                ->andWhere('a.institution = :i')->setParameter('i', $membership->getInstitution()->getId(), 'uuid')
                ->andWhere('a.archivedAt IS NULL')
                ->andWhere('a.expiresAt > :now')->setParameter('now', $now)
                ->orderBy('a.createdAt', 'DESC')
                ->setMaxResults(self::READER_LIMIT * 3)
                ->getQuery()
                ->getResult();
            foreach ($rows as $announcement) {
                $audience = $announcement->getAudience();
                if ($isStudent && AnnouncementAudience::Teachers === $audience) {
                    continue;
                }
                if ($isTeacher && AnnouncementAudience::Students === $audience) {
                    continue;
                }
                $classroom = $announcement->getClassroom();
                if (null !== $classroom && null !== $classroomIds && !\in_array($classroom->getId()->toRfc4122(), $classroomIds, true)) {
                    continue;
                }
                $visible[$announcement->getId()->toRfc4122()] = $announcement;
            }
        }
        $list = array_values($visible);
        usort($list, static fn (Announcement $a, Announcement $b): int => $b->getCreatedAt() <=> $a->getCreatedAt());

        return \array_slice($list, 0, self::READER_LIMIT);
    }

    /**
     * Who gets a notification for a new announcement: active students and/or teachers of the
     * institution (only those of the classroom when one is chosen), never the author.
     *
     * @return list<array{user: User, role: InstitutionMembershipRole}>
     */
    public function recipients(Announcement $announcement): array
    {
        $audience = $announcement->getAudience();
        $roles = match ($audience) {
            AnnouncementAudience::Students => [InstitutionMembershipRole::Student],
            AnnouncementAudience::Teachers => [InstitutionMembershipRole::Teacher],
            default => [InstitutionMembershipRole::Student, InstitutionMembershipRole::Teacher],
        };
        /** @var list<InstitutionMembership> $memberships */
        $memberships = $this->entityManager->createQueryBuilder()
            ->select('m', 'u')
            ->from(InstitutionMembership::class, 'm')
            ->innerJoin('m.user', 'u')
            ->andWhere('m.institution = :i')->setParameter('i', $announcement->getInstitution()->getId(), 'uuid')
            ->andWhere('m.status = :s')->setParameter('s', InstitutionMembershipStatus::Active)
            ->andWhere('m.role IN (:r)')->setParameter('r', $roles)
            ->setMaxResults(self::RECIPIENT_LIMIT)
            ->getQuery()
            ->getResult();
        $classroom = $announcement->getClassroom();
        $classroomId = $classroom?->getId()->toRfc4122();
        $authorId = $announcement->getAuthor()->getId()->toRfc4122();
        $out = [];
        foreach ($memberships as $membership) {
            $user = $membership->getUser();
            if ($user->getId()->toRfc4122() === $authorId || isset($out[$user->getId()->toRfc4122()])) {
                continue;
            }
            $role = $membership->getRole();
            if (null !== $classroomId) {
                $ids = InstitutionMembershipRole::Student === $role ? $this->studentClassroomIds($membership) : $this->teacherClassroomIds($membership);
                if (!\in_array($classroomId, $ids, true)) {
                    continue;
                }
            }
            $out[$user->getId()->toRfc4122()] = ['user' => $user, 'role' => $role];
        }

        return array_values($out);
    }

    /**
     * @return list<Classroom>
     */
    private function activeClassrooms(Institution $institution): array
    {
        /** @var list<Classroom> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Classroom::class, 'c')
            ->andWhere('c.institution = :i')->setParameter('i', $institution->getId(), 'uuid')
            ->andWhere('c.status = :s')->setParameter('s', ClassroomStatus::Active)
            ->orderBy('c.name', 'ASC')
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * @return list<string>
     */
    private function studentClassroomIds(InstitutionMembership $membership): array
    {
        /** @var list<ClassroomStudentEnrollment> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('e', 'c')
            ->from(ClassroomStudentEnrollment::class, 'e')
            ->innerJoin('e.classroom', 'c')
            ->andWhere('e.studentMembership = :m')->setParameter('m', $membership->getId(), 'uuid')
            ->andWhere('e.status = :s')->setParameter('s', StudentEnrollmentStatus::Active)
            ->getQuery()
            ->getResult();

        return array_map(static fn (ClassroomStudentEnrollment $e): string => $e->getClassroom()->getId()->toRfc4122(), $rows);
    }

    /**
     * @return list<string>
     */
    private function teacherClassroomIds(InstitutionMembership $membership): array
    {
        /** @var list<ClassroomTeacherAssignment> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('t', 'c')
            ->from(ClassroomTeacherAssignment::class, 't')
            ->innerJoin('t.classroom', 'c')
            ->andWhere('t.teacherMembership = :m')->setParameter('m', $membership->getId(), 'uuid')
            ->andWhere('t.status = :s')->setParameter('s', TeacherAssignmentStatus::Active)
            ->getQuery()
            ->getResult();

        return array_map(static fn (ClassroomTeacherAssignment $t): string => $t->getClassroom()->getId()->toRfc4122(), $rows);
    }
}
