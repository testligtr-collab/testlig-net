<?php

declare(strict_types=1);

namespace App\StudentNote;

use App\Dto\SecurityAuditContext;
use App\Entity\Classroom;
use App\Entity\ClassroomStudentEnrollment;
use App\Entity\StudentNote;
use App\Entity\User;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Enum\StudentEnrollmentStatus;
use App\Repository\StudentNoteRepository;
use App\Service\InvitationCodeDigestHasher;
use App\Service\SecurityAuditRecorder;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * M07 öğretmen notu. Callers resolve the classroom through their own access check
 * (teacher assignment or institution leadership); the student must be actively enrolled in it.
 */
final class StudentNoteManager
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly StudentNoteRepository $notes,
        private readonly InvitationCodeDigestHasher $hasher,
        private readonly SecurityAuditRecorder $audit,
        private readonly ClockInterface $clock,
        private readonly \App\Service\Notification\StudentNotificationFanout $notificationFanout,
        private readonly \Psr\Log\LoggerInterface $logger,
    ) {
    }

    /**
     * @return list<array{reference: string, name: string}>
     */
    public function students(Classroom $classroom): array
    {
        $out = [];
        foreach ($this->activeEnrollments($classroom) as $enrollment) {
            $user = $enrollment->getStudentMembership()->getUser();
            $out[] = [
                'reference' => $this->hasher->workspaceReference('student_enrollment', $enrollment->getId()),
                'name' => trim($user->getFirstName().' '.$user->getLastName()),
            ];
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return $out;
    }

    public function write(User $author, Classroom $classroom, string $enrollmentReference, string $body): StudentNote
    {
        $body = trim(str_replace("\r\n", "\n", $body));
        if ('' === $body || mb_strlen($body) > StudentNote::BODY_MAX) {
            throw new StudentNoteException('Not 1 ile '.StudentNote::BODY_MAX.' karakter arasında olmalı.');
        }
        if (1 === preg_match('/[<>]/', $body)) {
            throw new StudentNoteException('Not < veya > karakteri içeremez.');
        }
        $target = null;
        foreach ($this->activeEnrollments($classroom) as $enrollment) {
            if (hash_equals($this->hasher->workspaceReference('student_enrollment', $enrollment->getId()), $enrollmentReference)) {
                $target = $enrollment;
                break;
            }
        }
        if (null === $target) {
            throw new StudentNoteException('Öğrenci bu sınıfta değil.');
        }
        $student = $target->getStudentMembership()->getUser();
        $note = StudentNote::write($classroom, $student, $author, $body, $this->clock->now());
        $this->entityManager->persist($note);
        $this->audit->record(new SecurityAuditContext(
            action: SecurityAuditAction::StudentNoteWritten,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $author,
            subjectUser: $student,
            metadata: [
                'source' => 'student_note_manager',
                'reason_code' => 'student_note_write',
                'institution_id' => $classroom->getInstitution()->getId()->toRfc4122(),
                'classroom_id' => $classroom->getId()->toRfc4122(),
            ],
            captureRequestHashes: false,
        ), false);
        $this->entityManager->flush();
        try {
            $this->notificationFanout->afterNote($note);
        } catch (\Throwable $exception) {
            $this->logger->error('Student note notification failed.', ['note_id' => $note->getId()->toRfc4122(), 'exception' => $exception]);
        }

        return $note;
    }

    /**
     * Notes for the student's own page; opening the page marks them read.
     *
     * @return list<StudentNote>
     */
    public function readForStudent(User $student): array
    {
        $rows = $this->notes->forStudent($student);
        $now = $this->clock->now();
        $changed = false;
        foreach ($rows as $note) {
            if (null === $note->getReadAt()) {
                $note->markRead(\DateTimeImmutable::createFromInterface($now));
                $changed = true;
            }
        }
        if ($changed) {
            $this->entityManager->flush();
        }

        return $rows;
    }

    /**
     * An active classroom of the institution by its panel reference (leadership screens).
     */
    public function institutionClassroom(\App\Entity\Institution $institution, string $reference): ?Classroom
    {
        /** @var list<Classroom> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Classroom::class, 'c')
            ->andWhere('c.institution = :i')->setParameter('i', $institution->getId(), 'uuid')
            ->andWhere('c.status = :s')->setParameter('s', \App\Enum\ClassroomStatus::Active)
            ->getQuery()
            ->getResult();
        foreach ($rows as $classroom) {
            if (hash_equals($this->hasher->workspaceReference('classroom', $classroom->getId()), strtolower($reference))) {
                return $classroom;
            }
        }

        return null;
    }

    /**
     * @return list<ClassroomStudentEnrollment>
     */
    private function activeEnrollments(Classroom $classroom): array
    {
        /** @var list<ClassroomStudentEnrollment> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('e', 'm', 'u')
            ->from(ClassroomStudentEnrollment::class, 'e')
            ->innerJoin('e.studentMembership', 'm')
            ->innerJoin('m.user', 'u')
            ->andWhere('e.classroom = :c')->setParameter('c', $classroom->getId(), 'uuid')
            ->andWhere('e.status = :s')->setParameter('s', StudentEnrollmentStatus::Active)
            ->getQuery()
            ->getResult();

        return $rows;
    }
}
