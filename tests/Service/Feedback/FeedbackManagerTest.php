<?php

declare(strict_types=1);

namespace App\Tests\Service\Feedback;

use App\Entity\User;
use App\Enum\FeedbackStatus;
use App\Enum\FeedbackType;
use App\Enum\SecurityAuditAction;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Exception\FeedbackException;
use App\Repository\FeedbackSubmissionRepository;
use App\Repository\UserRepository;
use App\Service\Feedback\FeedbackManager;
use App\Service\Feedback\FeedbackText;
use App\Service\Support\SupportTicketManager;
use App\Service\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Uid\Uuid;

final class FeedbackManagerTest extends KernelTestCase
{
    private const SUBJECT = 'Soru çözüm ekranı önerisi';
    private const BODY = 'Gizli geri bildirim metni <script>alert(1)</script> uzunkelimeuzunkelime';

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $this->em = $em;
        $this->cleanup();
    }

    protected function tearDown(): void
    {
        $this->cleanup();
        parent::tearDown();
    }

    public function testTextValidationMatchesSupportRules(): void
    {
        self::assertSame('Konu 2 < 5 başlık', FeedbackText::subject("  Konu 2 < 5\n başlık "));
        self::assertSame("Satır 1\nSatır 2 uzun", FeedbackText::body("Satır 1\r\nSatır 2 uzun"));
        self::assertSame(str_repeat('k', FeedbackText::SUBJECT_MAX), FeedbackText::subject(str_repeat('k', FeedbackText::SUBJECT_MAX)));

        foreach (['', '   ', 'abcd', str_repeat('a', FeedbackText::SUBJECT_MAX + 1), "geçer\x07siz konu"] as $bad) {
            try {
                FeedbackText::subject($bad);
                self::fail('Expected invalid subject rejection.');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
        foreach (['', 'kısa', str_repeat('a', FeedbackText::BODY_MAX + 1), "Geçersiz \x07 karakter içeren mesaj"] as $bad) {
            try {
                FeedbackText::body($bad);
                self::fail('Expected invalid body rejection.');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertSame('Beşli', FeedbackText::subject('Beşli'));
        self::assertSame(str_repeat('m', FeedbackText::BODY_MAX), FeedbackText::body(str_repeat('m', FeedbackText::BODY_MAX)));
    }

    public function testCreateIsIdempotentPerFormTokenAndAuditOmitsText(): void
    {
        $owner = $this->createUser('feedback_mgr_owner@example.com', UserRole::Student);
        $manager = $this->manager();
        $token = Uuid::v4()->toRfc4122();

        $first = $manager->create($owner, $token, FeedbackType::Suggestion, self::SUBJECT, self::BODY);
        self::assertTrue($first->created);
        $second = $manager->create($owner, strtoupper($token), FeedbackType::Issue, 'Başka bir konu başlığı', 'Başka ve yeterince uzun bir mesaj.');
        self::assertFalse($second->created);
        self::assertSame($first->feedbackId->toRfc4122(), $second->feedbackId->toRfc4122());
        self::assertSame(1, $this->feedbackCount());

        $feedback = $this->repository()->findFreshById($first->feedbackId);
        self::assertNotNull($feedback);
        self::assertSame(FeedbackStatus::New, $feedback->getStatus());
        self::assertSame(FeedbackType::Suggestion, $feedback->getType());
        self::assertSame(0, $feedback->getVersion());
        self::assertNull($feedback->getStatusBeforeSpam());
        self::assertSame(self::BODY, $feedback->getBody());

        $other = $manager->create($owner, Uuid::v4()->toRfc4122(), FeedbackType::Issue, self::SUBJECT, self::BODY);
        self::assertTrue($other->created);
        self::assertSame(2, $this->feedbackCount());

        $metadata = $this->auditMetadata(SecurityAuditAction::FeedbackCreated);
        self::assertCount(2, $metadata);
        foreach ($metadata as $row) {
            $this->assertSafeAudit($row, 'new');
        }
    }

    public function testCreateRejectsInactiveAccountsAndInvalidInput(): void
    {
        $manager = $this->manager();
        $unverified = $this->createUser('feedback_mgr_unverified@example.com', UserRole::Student, verified: false);
        $suspended = $this->createUser('feedback_mgr_suspended@example.com', UserRole::Student);
        $suspended->transitionTo(UserStatus::Suspended);
        $this->em->flush();
        $active = $this->createUser('feedback_mgr_active@example.com', UserRole::Teacher);

        foreach ([$unverified, $suspended] as $account) {
            try {
                $manager->create($account, Uuid::v4()->toRfc4122(), FeedbackType::Suggestion, self::SUBJECT, self::BODY);
                self::fail('Inactive account must not create feedback.');
            } catch (FeedbackException $exception) {
                self::assertSame(FeedbackException::REASON_UNAUTHORIZED, $exception->getReason());
            }
        }

        foreach ([
            ['', self::SUBJECT, self::BODY, FeedbackException::REASON_INVALID_FORM],
            ['not-a-uuid', self::SUBJECT, self::BODY, FeedbackException::REASON_INVALID_FORM],
            [Uuid::v4()->toRfc4122(), 'abc', self::BODY, FeedbackException::REASON_INVALID_SUBJECT],
            [Uuid::v4()->toRfc4122(), str_repeat('k', FeedbackText::SUBJECT_MAX + 1), self::BODY, FeedbackException::REASON_INVALID_SUBJECT],
            [Uuid::v4()->toRfc4122(), self::SUBJECT, '   ', FeedbackException::REASON_INVALID_BODY],
            [Uuid::v4()->toRfc4122(), self::SUBJECT, str_repeat('a', FeedbackText::BODY_MAX + 1), FeedbackException::REASON_INVALID_BODY],
        ] as [$token, $subject, $body, $reason]) {
            try {
                $manager->create($active, $token, FeedbackType::Issue, $subject, $body);
                self::fail('Invalid input must be rejected: '.$reason);
            } catch (FeedbackException $exception) {
                self::assertSame($reason, $exception->getReason());
            }
        }

        self::assertSame(0, $this->feedbackCount());
        self::assertCount(0, $this->auditMetadata(SecurityAuditAction::FeedbackCreated));
    }

    public function testCreateRateLimitIsSeparateFromSupportTickets(): void
    {
        $owner = $this->createUser('feedback_mgr_limit@example.com', UserRole::Student);
        $manager = $this->manager();
        $token = Uuid::v4()->toRfc4122();
        $saved = $manager->create($owner, $token, FeedbackType::Suggestion, self::SUBJECT, self::BODY);

        $limiter = static::getContainer()->get('limiter.feedback_create');
        self::assertInstanceOf(RateLimiterFactory::class, $limiter);
        $bucket = $limiter->create($owner->getId()->toRfc4122());
        while ($bucket->consume(1)->isAccepted()) {
        }

        try {
            $manager->create($owner, Uuid::v4()->toRfc4122(), FeedbackType::Issue, self::SUBJECT, self::BODY);
            self::fail('Exhausted feedback limiter must reject a new entry.');
        } catch (FeedbackException $exception) {
            self::assertSame(FeedbackException::REASON_RATE_LIMITED, $exception->getReason());
        }

        $retry = $manager->create($owner, $token, FeedbackType::Suggestion, self::SUBJECT, self::BODY);
        self::assertFalse($retry->created);
        self::assertSame($saved->feedbackId->toRfc4122(), $retry->feedbackId->toRfc4122());
        self::assertSame(1, $this->feedbackCount());

        $support = static::getContainer()->get(SupportTicketManager::class);
        self::assertInstanceOf(SupportTicketManager::class, $support);
        $ticket = $support->create($owner, Uuid::v4()->toRfc4122(), 'Destek talebi konusu', 'Destek talebi için yeterince uzun metin.');
        self::assertTrue($ticket->created);
    }

    public function testReviewedSpamRestoreChainIsIdempotentAndAudited(): void
    {
        $owner = $this->createUser('feedback_mgr_chain_owner@example.com', UserRole::Student);
        $sa = $this->createUser('feedback_mgr_chain_sa@example.com', UserRole::SuperAdmin);
        $manager = $this->manager();
        $id = $manager->create($owner, Uuid::v4()->toRfc4122(), FeedbackType::Issue, self::SUBJECT, self::BODY)->feedbackId;

        self::assertTrue($manager->transition($sa->getId(), $id, 0, FeedbackStatus::New, FeedbackStatus::Reviewed));
        self::assertSame(['reviewed', null, 1], $this->state($id));
        self::assertFalse($manager->transition($sa->getId(), $id, 0, FeedbackStatus::New, FeedbackStatus::Reviewed));
        self::assertSame(['reviewed', null, 1], $this->state($id));

        self::assertTrue($manager->transition($sa->getId(), $id, 1, FeedbackStatus::Reviewed, FeedbackStatus::Spam));
        self::assertSame(['spam', 'reviewed', 2], $this->state($id));
        $spam = $this->repository()->findFreshById($id);
        self::assertNotNull($spam);
        self::assertNotNull($spam->getSpamMarkedAt());
        self::assertNotNull($spam->getReviewedAt());
        self::assertSame(FeedbackStatus::Reviewed, $spam->getUserFacingStatus());
        self::assertFalse($manager->transition($sa->getId(), $id, 1, FeedbackStatus::Reviewed, FeedbackStatus::Spam));
        self::assertSame(['spam', 'reviewed', 2], $this->state($id));

        self::assertSame(0, $this->repository()->adminPage(FeedbackStatus::New, 1, 25)->total);
        self::assertSame(0, $this->repository()->adminPage(null, 1, 25)->total);
        self::assertSame(1, $this->repository()->adminPage(FeedbackStatus::Spam, 1, 25)->total);

        self::assertTrue($manager->transition($sa->getId(), $id, 2, FeedbackStatus::Spam, FeedbackStatus::Reviewed));
        self::assertSame(['reviewed', null, 3], $this->state($id));
        $restored = $this->repository()->findFreshById($id);
        self::assertNotNull($restored);
        self::assertNull($restored->getSpamMarkedAt());
        self::assertFalse($manager->transition($sa->getId(), $id, 2, FeedbackStatus::Spam, FeedbackStatus::Reviewed));
        self::assertSame(['reviewed', null, 3], $this->state($id));

        foreach ([
            [SecurityAuditAction::FeedbackReviewed, 'reviewed'],
            [SecurityAuditAction::FeedbackMarkedSpam, 'spam'],
            [SecurityAuditAction::FeedbackSpamRestored, 'reviewed'],
        ] as [$action, $status]) {
            $rows = $this->auditMetadata($action);
            self::assertCount(1, $rows, $action->value);
            $this->assertSafeAudit($rows[0], $status);
        }
    }

    public function testSpamFromNewKeepsReceivedForOwnerAndRestoresToNew(): void
    {
        $owner = $this->createUser('feedback_mgr_new_owner@example.com', UserRole::Student);
        $sa = $this->createUser('feedback_mgr_new_sa@example.com', UserRole::SuperAdmin);
        $manager = $this->manager();
        $id = $manager->create($owner, Uuid::v4()->toRfc4122(), FeedbackType::Suggestion, self::SUBJECT, self::BODY)->feedbackId;

        self::assertTrue($manager->transition($sa->getId(), $id, 0, FeedbackStatus::New, FeedbackStatus::Spam));
        self::assertSame(['spam', 'new', 1], $this->state($id));
        $spam = $this->repository()->findFreshById($id);
        self::assertNotNull($spam);
        self::assertSame(FeedbackStatus::New, $spam->getUserFacingStatus());
        self::assertSame('Alındı', $spam->getUserFacingStatus()->userLabel());
        self::assertNull($spam->getReviewedAt());

        try {
            $manager->transition($sa->getId(), $id, 1, FeedbackStatus::Spam, FeedbackStatus::Reviewed);
            self::fail('Restore must target the stored pre-spam status.');
        } catch (FeedbackException $exception) {
            self::assertSame(FeedbackException::REASON_INVALID_FORM, $exception->getReason());
        }
        self::assertSame(['spam', 'new', 1], $this->state($id));

        self::assertTrue($manager->transition($sa->getId(), $id, 1, FeedbackStatus::Spam, FeedbackStatus::New));
        self::assertSame(['new', null, 2], $this->state($id));

        $this->em->getConnection()->executeStatement(
            "UPDATE feedback_submissions SET status = 'spam', status_before_spam = NULL, version = 7 WHERE id = :id",
            ['id' => $id->toBinary()],
        );
        $legacy = $this->repository()->findFreshById($id);
        self::assertNotNull($legacy);
        self::assertSame(FeedbackStatus::Reviewed, $legacy->getUserFacingStatus());
        self::assertTrue($manager->transition($sa->getId(), $id, 7, FeedbackStatus::Spam, FeedbackStatus::Reviewed));
        self::assertSame(['reviewed', null, 8], $this->state($id));
    }

    public function testStaleVersionInvalidPairsAndNonSuperAdminAreRejected(): void
    {
        $owner = $this->createUser('feedback_mgr_guard_owner@example.com', UserRole::Student);
        $sa = $this->createUser('feedback_mgr_guard_sa@example.com', UserRole::SuperAdmin);
        $admin = $this->createUser('feedback_mgr_guard_admin@example.com', UserRole::Admin);
        $moderator = $this->createUser('feedback_mgr_guard_mod@example.com', UserRole::Moderator);
        $manager = $this->manager();
        $id = $manager->create($owner, Uuid::v4()->toRfc4122(), FeedbackType::Issue, self::SUBJECT, self::BODY)->feedbackId;

        foreach ([$admin, $moderator, $owner] as $actor) {
            try {
                $manager->transition($actor->getId(), $id, 0, FeedbackStatus::New, FeedbackStatus::Reviewed);
                self::fail('Only an active verified SuperAdmin may moderate feedback.');
            } catch (FeedbackException $exception) {
                self::assertSame(FeedbackException::REASON_UNAUTHORIZED, $exception->getReason());
            }
        }

        foreach ([
            [0, FeedbackStatus::New, FeedbackStatus::New],
            [0, FeedbackStatus::Reviewed, FeedbackStatus::New],
            [0, FeedbackStatus::Reviewed, FeedbackStatus::Reviewed],
            [0, FeedbackStatus::Spam, FeedbackStatus::Spam],
            [-1, FeedbackStatus::New, FeedbackStatus::Reviewed],
        ] as [$version, $expected, $target]) {
            try {
                $manager->transition($sa->getId(), $id, $version, $expected, $target);
                self::fail(\sprintf('Pair %s→%s v%d must be invalid.', $expected->value, $target->value, $version));
            } catch (FeedbackException $exception) {
                self::assertSame(FeedbackException::REASON_INVALID_FORM, $exception->getReason());
            }
        }

        foreach ([
            [3, FeedbackStatus::New, FeedbackStatus::Reviewed],
            [0, FeedbackStatus::Reviewed, FeedbackStatus::Spam],
            [0, FeedbackStatus::Spam, FeedbackStatus::Reviewed],
        ] as [$version, $expected, $target]) {
            try {
                $manager->transition($sa->getId(), $id, $version, $expected, $target);
                self::fail('Stale expectation must conflict.');
            } catch (FeedbackException $exception) {
                self::assertSame(FeedbackException::REASON_CONFLICT, $exception->getReason());
            }
        }

        try {
            $manager->transition($sa->getId(), Uuid::v7(), 0, FeedbackStatus::New, FeedbackStatus::Reviewed);
            self::fail('Unknown feedback must be not found.');
        } catch (FeedbackException $exception) {
            self::assertSame(FeedbackException::REASON_NOT_FOUND, $exception->getReason());
        }

        self::assertSame(['new', null, 0], $this->state($id));
        foreach ([SecurityAuditAction::FeedbackReviewed, SecurityAuditAction::FeedbackMarkedSpam, SecurityAuditAction::FeedbackSpamRestored] as $action) {
            self::assertCount(0, $this->auditMetadata($action));
        }
    }

    public function testOwnerListAndDetailAreIsolated(): void
    {
        $owner = $this->createUser('feedback_mgr_iso_owner@example.com', UserRole::Student);
        $intruder = $this->createUser('feedback_mgr_iso_other@example.com', UserRole::Student);
        $created = $this->manager()->create($owner, Uuid::v4()->toRfc4122(), FeedbackType::Suggestion, self::SUBJECT, self::BODY);

        $repository = $this->repository();
        self::assertNotNull($repository->findOwnedById($owner, $created->feedbackId));
        self::assertNull($repository->findOwnedById($intruder, $created->feedbackId));
        self::assertSame(1, $repository->ownerPage($owner, 1, 20)->total);
        self::assertSame(0, $repository->ownerPage($intruder, 1, 20)->total);
        self::assertSame([], $repository->ownerPage($intruder, 1, 20)->rows);
    }

    private function assertSafeAudit(string $row, string $status): void
    {
        self::assertStringNotContainsString('alert(1)', $row);
        self::assertStringNotContainsString('uzunkelime', $row);
        self::assertStringNotContainsString('Soru çözüm', $row);
        self::assertStringNotContainsString('feedback_mgr_', $row);
        $decoded = json_decode($row, true);
        self::assertIsArray($decoded);
        $keys = array_map('strval', array_keys($decoded));
        sort($keys);
        self::assertSame(['resource_id', 'resource_type', 'status'], $keys);
        self::assertSame('feedback', $decoded['resource_type']);
        self::assertSame($status, $decoded['status']);
    }

    private function manager(): FeedbackManager
    {
        $manager = static::getContainer()->get(FeedbackManager::class);
        self::assertInstanceOf(FeedbackManager::class, $manager);

        return $manager;
    }

    private function repository(): FeedbackSubmissionRepository
    {
        $repository = static::getContainer()->get(FeedbackSubmissionRepository::class);
        self::assertInstanceOf(FeedbackSubmissionRepository::class, $repository);

        return $repository;
    }

    private function feedbackCount(): int
    {
        return (int) $this->em->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM feedback_submissions f INNER JOIN users u ON u.id = f.owner_id WHERE u.normalized_email LIKE 'feedback_mgr_%@example.com'",
        );
    }

    /**
     * @return array{0: string, 1: string|null, 2: int}
     */
    private function state(Uuid $id): array
    {
        $row = $this->em->getConnection()->fetchAssociative(
            'SELECT status, status_before_spam, version FROM feedback_submissions WHERE id = :id',
            ['id' => $id->toBinary()],
        );
        self::assertIsArray($row);
        $before = $row['status_before_spam'];

        return [(string) $row['status'], null === $before ? null : (string) $before, (int) $row['version']];
    }

    /**
     * @return list<string>
     */
    private function auditMetadata(SecurityAuditAction $action): array
    {
        $rows = $this->em->getConnection()->fetchFirstColumn(
            'SELECT metadata FROM security_audit_events WHERE action = :action ORDER BY occurred_at ASC',
            ['action' => $action->value],
        );
        $out = [];
        foreach ($rows as $row) {
            self::assertIsString($row);
            $out[] = $row;
        }

        return $out;
    }

    private function createUser(string $email, UserRole $role, bool $verified = true): User
    {
        $factory = static::getContainer()->get(UserFactory::class);
        self::assertInstanceOf(UserFactory::class, $factory);
        $initial = $role->isPrivilegedBootstrapRole() ? UserRole::Teacher : $role;
        $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', 'Test', 'Kullanici', $initial);
        if ($verified) {
            $user->markEmailVerified(new \DateTimeImmutable('2026-01-01 00:00:00'));
            $user->transitionTo(UserStatus::Active);
        }
        if ($initial !== $role) {
            $user->addGlobalRole($role);
        }
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        $users->save($user);

        return $user;
    }

    private function cleanup(): void
    {
        $conn = $this->em->getConnection();
        if ($conn->isTransactionActive()) {
            $conn->rollBack();
        }
        $sm = $conn->createSchemaManager();
        if ($sm->tablesExist(['feedback_submissions'])) {
            $conn->executeStatement("DELETE FROM feedback_submissions WHERE owner_id IN (SELECT id FROM users WHERE normalized_email LIKE 'feedback_mgr_%@example.com')");
        }
        if ($sm->tablesExist(['support_tickets'])) {
            $conn->executeStatement("DELETE FROM support_tickets WHERE owner_id IN (SELECT id FROM users WHERE normalized_email LIKE 'feedback_mgr_%@example.com')");
        }
        if ($sm->tablesExist(['security_audit_events'])) {
            $conn->executeStatement("DELETE FROM security_audit_events WHERE action IN ('feedback_created', 'feedback_reviewed', 'feedback_marked_spam', 'feedback_spam_restored', 'support_ticket_created')");
        }
        if ($sm->tablesExist(['users'])) {
            $conn->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'feedback_mgr_%@example.com'");
        }
    }
}
