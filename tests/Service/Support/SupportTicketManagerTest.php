<?php

declare(strict_types=1);

namespace App\Tests\Service\Support;

use App\Entity\User;
use App\Enum\SecurityAuditAction;
use App\Enum\StaffSection;
use App\Enum\SupportTicketStatus;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Exception\SupportTicketException;
use App\Repository\SupportTicketRepository;
use App\Repository\UserRepository;
use App\Service\Support\SupportTicketManager;
use App\Service\Support\SupportTicketText;
use App\Service\UserFactory;
use App\Tests\Support\RoleSectionsTestHelper;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class SupportTicketManagerTest extends KernelTestCase
{
    private const SUBJECT = 'Giriş sorunu yaşıyorum';
    private const BODY = 'Gizli talep metni <script>alert(1)</script> uzunkelimeuzunkelime';
    private const REPLY = 'Gizli yanıt metni: oturumu kapatıp yeniden deneyin.';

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
        RoleSectionsTestHelper::reset(static::getContainer());
        $this->cleanup();
        parent::tearDown();
    }

    public function testTextValidationKeepsPlainTextAndRejectsInvalidInput(): void
    {
        self::assertSame('Konu 2 < 5 başlık', SupportTicketText::subject("  Konu 2 < 5\n başlık "));
        self::assertSame("Satır 1\nSatır 2 uzun", SupportTicketText::body("Satır 1\r\nSatır 2 uzun"));

        foreach (['', '   ', 'abcd', str_repeat('a', SupportTicketText::SUBJECT_MAX + 1), "geçer\x07siz konu"] as $bad) {
            try {
                SupportTicketText::subject($bad);
                self::fail('Expected invalid subject rejection.');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
        foreach (['', 'kısa', str_repeat('a', SupportTicketText::BODY_MAX + 1)] as $bad) {
            try {
                SupportTicketText::body($bad);
                self::fail('Expected invalid body rejection.');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertTrue(SupportTicketText::isRequestToken(Uuid::v4()->toRfc4122()));
        self::assertFalse(SupportTicketText::isRequestToken('not-a-token'));
    }

    public function testCreateIsIdempotentPerFormTokenAndAuditOmitsText(): void
    {
        $owner = $this->createUser('support_mgr_owner@example.com', UserRole::Student);
        $manager = $this->manager();
        $token = Uuid::v4()->toRfc4122();

        $first = $manager->create($owner, $token, self::SUBJECT, self::BODY);
        self::assertTrue($first->created);
        $second = $manager->create($owner, strtoupper($token), self::SUBJECT, self::BODY);
        self::assertFalse($second->created);
        self::assertSame($first->ticketId->toRfc4122(), $second->ticketId->toRfc4122());
        self::assertSame(1, $this->ticketCount());

        $ticket = $this->repository()->findFreshById($first->ticketId);
        self::assertNotNull($ticket);
        self::assertSame(SupportTicketStatus::Awaiting, $ticket->getStatus());
        self::assertSame(0, $ticket->getVersion());
        self::assertNull($ticket->getReplyBody());
        self::assertSame(self::BODY, $ticket->getBody());

        $other = $manager->create($owner, Uuid::v4()->toRfc4122(), self::SUBJECT, self::BODY);
        self::assertTrue($other->created);
        self::assertSame(2, $this->ticketCount());

        $metadata = $this->auditMetadata(SecurityAuditAction::SupportTicketCreated);
        self::assertCount(2, $metadata);
        foreach ($metadata as $row) {
            self::assertStringNotContainsString('alert(1)', $row);
            self::assertStringNotContainsString('uzunkelime', $row);
            self::assertStringNotContainsString('Giriş sorunu', $row);
            self::assertStringNotContainsString('support_mgr_owner', $row);
            $decoded = json_decode($row, true);
            self::assertIsArray($decoded);
            self::assertSame(['resource_id', 'resource_type', 'status'], $this->sortedKeys($decoded));
            self::assertSame('support_ticket', $decoded['resource_type']);
            self::assertSame('awaiting', $decoded['status']);
        }
    }

    public function testCreateRejectsInactiveAccountsAndInvalidInput(): void
    {
        $manager = $this->manager();
        $unverified = $this->createUser('support_mgr_unverified@example.com', UserRole::Student, verified: false);
        $suspended = $this->createUser('support_mgr_suspended@example.com', UserRole::Student);
        $suspended->transitionTo(UserStatus::Suspended);
        $this->em->flush();
        $active = $this->createUser('support_mgr_active@example.com', UserRole::Teacher);

        foreach ([$unverified, $suspended] as $account) {
            try {
                $manager->create($account, Uuid::v4()->toRfc4122(), self::SUBJECT, self::BODY);
                self::fail('Inactive account must not create a support ticket.');
            } catch (SupportTicketException $exception) {
                self::assertSame(SupportTicketException::REASON_UNAUTHORIZED, $exception->getReason());
            }
        }

        foreach ([
            ['', self::SUBJECT, self::BODY, SupportTicketException::REASON_INVALID_FORM],
            ['not-a-uuid', self::SUBJECT, self::BODY, SupportTicketException::REASON_INVALID_FORM],
            [Uuid::v4()->toRfc4122(), 'abc', self::BODY, SupportTicketException::REASON_INVALID_SUBJECT],
            [Uuid::v4()->toRfc4122(), self::SUBJECT, str_repeat('a', SupportTicketText::BODY_MAX + 1), SupportTicketException::REASON_INVALID_BODY],
        ] as [$token, $subject, $body, $reason]) {
            try {
                $manager->create($active, $token, $subject, $body);
                self::fail('Invalid input must be rejected: '.$reason);
            } catch (SupportTicketException $exception) {
                self::assertSame($reason, $exception->getReason());
            }
        }

        self::assertSame(0, $this->ticketCount());
    }

    public function testOwnerListAndDetailAreIsolated(): void
    {
        $owner = $this->createUser('support_mgr_iso_owner@example.com', UserRole::Student);
        $intruder = $this->createUser('support_mgr_iso_other@example.com', UserRole::Student);
        $created = $this->manager()->create($owner, Uuid::v4()->toRfc4122(), self::SUBJECT, self::BODY);

        $repository = $this->repository();
        self::assertNotNull($repository->findOwnedById($owner, $created->ticketId));
        self::assertNull($repository->findOwnedById($intruder, $created->ticketId));
        self::assertSame(1, $repository->ownerPage($owner, 1, 20)->total);
        self::assertSame(0, $repository->ownerPage($intruder, 1, 20)->total);
        self::assertSame([], $repository->ownerPage($intruder, 1, 20)->rows);
    }

    public function testSuperAdminRepliesOnceAndStaleSecondReplyDoesNotOverwrite(): void
    {
        $owner = $this->createUser('support_mgr_reply_owner@example.com', UserRole::Student);
        $sa = $this->createUser('support_mgr_reply_sa@example.com', UserRole::SuperAdmin);
        $manager = $this->manager();
        $created = $manager->create($owner, Uuid::v4()->toRfc4122(), self::SUBJECT, self::BODY);

        $replied = $manager->reply($sa->getId(), $created->ticketId, 0, SupportTicketStatus::Awaiting, self::REPLY);
        self::assertSame(SupportTicketStatus::Answered, $replied->getStatus());
        self::assertSame(1, $replied->getVersion());

        foreach ([0, 1] as $staleVersion) {
            try {
                $manager->reply($sa->getId(), $created->ticketId, $staleVersion, SupportTicketStatus::Awaiting, 'İkinci yanıt asla yazılmamalı.');
                self::fail('Second reply must fail.');
            } catch (SupportTicketException $exception) {
                self::assertSame(SupportTicketException::REASON_ALREADY_REPLIED, $exception->getReason());
            }
        }

        $row = $this->ticketRow($created->ticketId);
        self::assertSame('answered', $row['status']);
        self::assertSame(self::REPLY, $row['reply_body']);
        self::assertSame(1, (int) $row['version']);

        $metadata = $this->auditMetadata(SecurityAuditAction::SupportTicketReplied);
        self::assertCount(1, $metadata);
        self::assertStringNotContainsString('Gizli yanıt', $metadata[0]);
        self::assertStringNotContainsString('Gizli talep', $metadata[0]);
        $decoded = json_decode($metadata[0], true);
        self::assertIsArray($decoded);
        self::assertSame(['resource_id', 'resource_type', 'status'], $this->sortedKeys($decoded));
        self::assertSame('answered', $decoded['status']);
    }

    public function testOwnerWritesAgainSupportAnswersAgainAndClosingEndsTheThread(): void
    {
        $owner = $this->createUser('support_mgr_thread_owner@example.com', UserRole::Student);
        $other = $this->createUser('support_mgr_thread_other@example.com', UserRole::Student);
        $sa = $this->createUser('support_mgr_thread_sa@example.com', UserRole::SuperAdmin);
        $manager = $this->manager();
        $created = $manager->create($owner, Uuid::v4()->toRfc4122(), self::SUBJECT, self::BODY);
        $manager->reply($sa->getId(), $created->ticketId, 0, SupportTicketStatus::Awaiting, self::REPLY);

        try {
            $manager->followUp($other, $created->ticketId, 1, 'Başkasının talebine yazmaya çalışıyorum.');
            self::fail('Only the owner writes on a ticket.');
        } catch (SupportTicketException $exception) {
            self::assertSame(SupportTicketException::REASON_NOT_FOUND, $exception->getReason());
        }
        try {
            $manager->followUp($owner, $created->ticketId, 0, 'Eski sürümle yazılan mesaj.');
            self::fail('Stale version must conflict.');
        } catch (SupportTicketException $exception) {
            self::assertSame(SupportTicketException::REASON_CONFLICT, $exception->getReason());
        }
        try {
            $manager->followUp($owner, $created->ticketId, 1, 'kısa');
            self::fail('Too short message is rejected.');
        } catch (SupportTicketException $exception) {
            self::assertSame(SupportTicketException::REASON_INVALID_BODY, $exception->getReason());
        }

        $ticket = $manager->followUp($owner, $created->ticketId, 1, 'Hâlâ giriş yapamıyorum, ne yapmalıyım?');
        self::assertSame(SupportTicketStatus::Awaiting, $ticket->getStatus());
        self::assertSame(2, $ticket->getVersion());

        $ticket = $manager->reply($sa->getId(), $created->ticketId, 2, SupportTicketStatus::Awaiting, 'Parolanı sıfırlayıp yeniden dene lütfen.');
        self::assertSame(SupportTicketStatus::Answered, $ticket->getStatus());
        self::assertSame(self::REPLY, $this->ticketRow($created->ticketId)['reply_body'], 'The first answer never changes.');
        $messages = $this->repository()->messagesFor($ticket);
        self::assertCount(2, $messages);
        self::assertFalse($messages[0]->isFromStaff());
        self::assertTrue($messages[1]->isFromStaff());

        $ticket = $manager->close($owner, $created->ticketId, 3);
        self::assertSame(SupportTicketStatus::Closed, $ticket->getStatus());
        try {
            $manager->followUp($owner, $created->ticketId, 4, 'Kapalı talebe yeni bir mesaj daha.');
            self::fail('A closed ticket takes no messages.');
        } catch (SupportTicketException $exception) {
            self::assertSame(SupportTicketException::REASON_CLOSED, $exception->getReason());
        }
        try {
            $manager->reply($sa->getId(), $created->ticketId, 4, SupportTicketStatus::Awaiting, 'Kapalı talebe destek yanıtı.');
            self::fail('A closed ticket takes no answers.');
        } catch (SupportTicketException $exception) {
            self::assertSame(SupportTicketException::REASON_CLOSED, $exception->getReason());
        }
        self::assertCount(1, $this->auditMetadata(SecurityAuditAction::SupportTicketFollowedUp));
        self::assertCount(1, $this->auditMetadata(SecurityAuditAction::SupportTicketClosed));
        self::assertSame(1, $this->repository()->countByStatus()['closed']);
    }

    public function testModeratorAnswersOnlyWithTheSupportGrant(): void
    {
        // Rol bölümleri: moderatörün “Destek” bölümü kapalıyken eski kural sınanır.
        RoleSectionsTestHelper::close(static::getContainer(), UserRole::Moderator, StaffSection::Support);
        $owner = $this->createUser('support_mgr_grant_owner@example.com', UserRole::Student);
        $sa = $this->createUser('support_mgr_grant_sa@example.com', UserRole::SuperAdmin);
        $moderator = $this->createUser('support_mgr_grant_mod@example.com', UserRole::Moderator);
        $manager = $this->manager();
        $created = $manager->create($owner, Uuid::v4()->toRfc4122(), self::SUBJECT, self::BODY);
        try {
            $manager->reply($moderator->getId(), $created->ticketId, 0, SupportTicketStatus::Awaiting, self::REPLY);
            self::fail('A moderator without the grant cannot answer.');
        } catch (SupportTicketException $exception) {
            self::assertSame(SupportTicketException::REASON_UNAUTHORIZED, $exception->getReason());
        }
        $grants = static::getContainer()->get(\App\Service\UserModulePermissionManager::class);
        self::assertInstanceOf(\App\Service\UserModulePermissionManager::class, $grants);
        $grants->replace($sa->getId(), $moderator->getId(), 0, [\App\Enum\ModeratorModuleGrant::SupportManage->value]);
        $ticket = $manager->reply($moderator->getId(), $created->ticketId, 0, SupportTicketStatus::Awaiting, self::REPLY);
        self::assertSame(SupportTicketStatus::Answered, $ticket->getStatus());
    }

    public function testConcurrentReplyCommittedMidTransactionFailsClosedViaLockingRead(): void
    {
        $owner = $this->createUser('support_mgr_conc_owner@example.com', UserRole::Student);
        $sa = $this->createUser('support_mgr_conc_sa@example.com', UserRole::SuperAdmin);
        $otherSa = $this->createUser('support_mgr_conc_sa2@example.com', UserRole::SuperAdmin);
        $manager = $this->manager();
        $created = $manager->create($owner, Uuid::v4()->toRfc4122(), self::SUBJECT, self::BODY);
        $this->em->clear();

        // Transaction 1 pins a REPEATABLE READ snapshot while the ticket still looks awaiting.
        $conn1 = $this->em->getConnection();
        $conn1->beginTransaction();
        self::assertSame('awaiting', $conn1->fetchOne(
            'SELECT status FROM support_tickets WHERE id = :id',
            ['id' => $created->ticketId->toBinary()],
        ));

        // Another SuperAdmin's reply commits on an independent connection.
        $conn2 = DriverManager::getConnection($conn1->getParams());
        try {
            $conn2->beginTransaction();
            $conn2->executeStatement(
                "UPDATE support_tickets SET status = 'answered', reply_body = :reply, replied_by_id = :by, replied_at = UTC_TIMESTAMP(), version = version + 1 WHERE id = :id",
                ['reply' => self::REPLY, 'by' => $otherSa->getId()->toBinary(), 'id' => $created->ticketId->toBinary()],
            );
            $conn2->commit();
        } finally {
            $conn2->close();
        }

        // Snapshot read inside transaction 1 still sees the stale state.
        self::assertSame('awaiting', $conn1->fetchOne(
            'SELECT status FROM support_tickets WHERE id = :id',
            ['id' => $created->ticketId->toBinary()],
        ));

        try {
            $manager->reply($sa->getId(), $created->ticketId, 0, SupportTicketStatus::Awaiting, 'Geç kalan ikinci yanıt yazılmamalı.');
            self::fail('In-flight reply must fail once a concurrent reply commits.');
        } catch (SupportTicketException $exception) {
            self::assertSame(SupportTicketException::REASON_ALREADY_REPLIED, $exception->getReason());
        } finally {
            if ($conn1->isTransactionActive()) {
                $conn1->rollBack();
            }
        }

        $row = $this->ticketRow($created->ticketId);
        self::assertSame('answered', $row['status']);
        self::assertSame(self::REPLY, $row['reply_body']);
        self::assertSame(1, (int) $row['version']);
        self::assertCount(0, $this->auditMetadata(SecurityAuditAction::SupportTicketReplied));
    }

    public function testStaleVersionWhileAwaitingConflictsAndNonSuperAdminIsRejected(): void
    {
        // Rol bölümleri: moderatörün “Destek” bölümü kapalıyken eski kural sınanır.
        RoleSectionsTestHelper::close(static::getContainer(), UserRole::Moderator, StaffSection::Support);
        $owner = $this->createUser('support_mgr_stale_owner@example.com', UserRole::Student);
        $sa = $this->createUser('support_mgr_stale_sa@example.com', UserRole::SuperAdmin);
        $admin = $this->createUser('support_mgr_stale_admin@example.com', UserRole::Admin);
        $moderator = $this->createUser('support_mgr_stale_mod@example.com', UserRole::Moderator);
        $manager = $this->manager();
        $created = $manager->create($owner, Uuid::v4()->toRfc4122(), self::SUBJECT, self::BODY);

        foreach ([$admin, $moderator, $owner] as $actor) {
            try {
                $manager->reply($actor->getId(), $created->ticketId, 0, SupportTicketStatus::Awaiting, self::REPLY);
                self::fail('Only an active verified SuperAdmin may reply.');
            } catch (SupportTicketException $exception) {
                self::assertSame(SupportTicketException::REASON_UNAUTHORIZED, $exception->getReason());
            }
        }

        try {
            $manager->reply($sa->getId(), $created->ticketId, 0, SupportTicketStatus::Answered, self::REPLY);
            self::fail('Expected status other than awaiting must be rejected.');
        } catch (SupportTicketException $exception) {
            self::assertSame(SupportTicketException::REASON_INVALID_FORM, $exception->getReason());
        }

        try {
            $manager->reply($sa->getId(), $created->ticketId, 0, SupportTicketStatus::Awaiting, 'kısa');
            self::fail('Short reply must be rejected.');
        } catch (SupportTicketException $exception) {
            self::assertSame(SupportTicketException::REASON_INVALID_REPLY, $exception->getReason());
        }

        $this->em->getConnection()->executeStatement(
            'UPDATE support_tickets SET version = 3 WHERE id = :id',
            ['id' => $created->ticketId->toBinary()],
        );
        try {
            $manager->reply($sa->getId(), $created->ticketId, 0, SupportTicketStatus::Awaiting, self::REPLY);
            self::fail('Stale expected_version must conflict.');
        } catch (SupportTicketException $exception) {
            self::assertSame(SupportTicketException::REASON_CONFLICT, $exception->getReason());
        }

        try {
            $manager->reply($sa->getId(), Uuid::v7(), 0, SupportTicketStatus::Awaiting, self::REPLY);
            self::fail('Unknown ticket must be not found.');
        } catch (SupportTicketException $exception) {
            self::assertSame(SupportTicketException::REASON_NOT_FOUND, $exception->getReason());
        }

        $row = $this->ticketRow($created->ticketId);
        self::assertSame('awaiting', $row['status']);
        self::assertNull($row['reply_body']);
        self::assertCount(0, $this->auditMetadata(SecurityAuditAction::SupportTicketReplied));
    }

    private function manager(): SupportTicketManager
    {
        $manager = static::getContainer()->get(SupportTicketManager::class);
        self::assertInstanceOf(SupportTicketManager::class, $manager);

        return $manager;
    }

    private function repository(): SupportTicketRepository
    {
        $repository = static::getContainer()->get(SupportTicketRepository::class);
        self::assertInstanceOf(SupportTicketRepository::class, $repository);

        return $repository;
    }

    private function ticketCount(): int
    {
        return (int) $this->em->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM support_tickets t INNER JOIN users u ON u.id = t.owner_id WHERE u.normalized_email LIKE 'support_mgr_%@example.com'",
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function ticketRow(Uuid $id): array
    {
        $row = $this->em->getConnection()->fetchAssociative(
            'SELECT status, reply_body, version FROM support_tickets WHERE id = :id',
            ['id' => $id->toBinary()],
        );
        self::assertIsArray($row);

        return $row;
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

    /**
     * @param array<mixed> $decoded
     *
     * @return list<string>
     */
    private function sortedKeys(array $decoded): array
    {
        $keys = array_map('strval', array_keys($decoded));
        sort($keys);

        return $keys;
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
        if ($sm->tablesExist(['user_notifications'])) {
            $conn->executeStatement("DELETE FROM user_notifications WHERE recipient_id IN (SELECT id FROM users WHERE normalized_email LIKE 'support_mgr_%@example.com')");
        }
        if ($sm->tablesExist(['support_tickets'])) {
            $conn->executeStatement("DELETE FROM support_tickets WHERE owner_id IN (SELECT id FROM users WHERE normalized_email LIKE 'support_mgr_%@example.com')");
        }
        if ($sm->tablesExist(['security_audit_events'])) {
            $conn->executeStatement("DELETE FROM security_audit_events WHERE action IN ('support_ticket_created', 'support_ticket_replied', 'support_ticket_followed_up', 'support_ticket_closed')");
        }
        if ($sm->tablesExist(['users'])) {
            $conn->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'support_mgr_%@example.com'");
        }
    }
}
