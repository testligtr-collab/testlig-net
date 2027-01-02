<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Entity\User;
use App\Enum\StaffSection;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\UserRepository;
use App\Service\UserFactory;
use App\Tests\Support\RoleSectionsTestHelper;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Uid\Uuid;

final class AdminSupportTicketFlowTest extends WebTestCase
{
    private const SUBJECT = 'Deneme sınavı sonucu görünmüyor';
    private const BODY = 'Sınavı bitirdim ama <i>sonuç</i> sayfası boş geliyor.';
    private const REPLY = "Merhaba, sonuç sayfası <script>alert(1)</script> düzeltildi.\nTekrar dener misin?";
    private const STALE_REPLY = 'İkinci sekmeden gelen eski yanıt metni.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanup();
    }

    protected function tearDown(): void
    {
        try {
            RoleSectionsTestHelper::reset(static::getContainer());
        } catch (\Throwable) {
        }
        $this->cleanup();
        parent::tearDown();
    }

    public function testSuperAdminRepliesOnceAndOwnerReadsReply(): void
    {
        $owner = $this->createUser('support_admin_owner@example.com', UserRole::Student);
        $this->createUser('support_admin_sa@example.com', UserRole::SuperAdmin);

        $ownerClient = $this->browser();
        $this->submitLogin($ownerClient, $owner->getEmail());
        $ticketId = $this->createTicket($ownerClient);
        $detailPath = '/yonetim/bolum/destek/'.$ticketId;

        $sa = $this->browser();
        $this->submitLogin($sa, 'support_admin_sa@example.com');

        $sa->request('GET', '/yonetim');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[href="/yonetim/bolum/destek"]');

        $sa->request('GET', '/yonetim/bolum/destek');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('h1', 'Destek talepleri');
        self::assertSelectorExists('[data-testid="admin-support-filters"]');
        $row = $this->rowFor($sa->getCrawler(), $ticketId);
        self::assertSame('awaiting', $row->attr('data-status'));
        self::assertStringContainsString(self::SUBJECT, $row->text());
        self::assertStringNotContainsString('sonuç</i>', $sa->getResponse()->getContent() ?: '');

        $sa->request('GET', '/yonetim/bolum/destek?status=awaiting');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->rowFor($sa->getCrawler(), $ticketId));
        $sa->request('GET', '/yonetim/bolum/destek?status=answered');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $this->rowFor($sa->getCrawler(), $ticketId));
        $sa->request('GET', '/yonetim/bolum/destek?status=bilinmeyen');
        self::assertResponseStatusCodeSame(404);

        $sa->disableReboot();
        $crawler = $sa->request('GET', $detailPath);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('[data-testid="admin-support-subject"]', self::SUBJECT);
        self::assertSelectorTextContains('[data-testid="admin-support-status"]', 'Yanıt bekliyor');
        self::assertSelectorTextSame('[data-testid="admin-support-owner-email"]', $owner->getEmail());
        self::assertStringContainsString('&lt;i&gt;sonuç&lt;/i&gt;', (string) $sa->getResponse()->getContent());
        self::assertSame('0', $crawler->filter('input[name="expected_version"]')->attr('value'));
        self::assertSame('awaiting', $crawler->filter('input[name="expected_status"]')->attr('value'));
        // GET must not mutate.
        $sa->request('GET', $detailPath);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="admin-support-reply-form"]');

        // Keep a single KernelBrowser through the write: createClient()/kernel shutdown
        // between CSRF read and POST leaves the session half-alive and the POST can no-op as GET 200.
        $token = (string) $sa->getCrawler()->filter('input[name="_token"]')->attr('value');
        $sa->request('POST', $detailPath.'/yanitla', [
            '_token' => $token,
            'expected_version' => '0',
            'expected_status' => 'awaiting',
            'reply_body' => self::REPLY,
        ]);
        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects($detailPath, 303);
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        $sa->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="admin-support-status"]', 'Yanıtlandı');
        self::assertSelectorExists('[data-testid="admin-support-reply"]');
        self::assertSelectorNotExists('[data-testid="admin-support-reply-form"]');
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', (string) $sa->getResponse()->getContent());

        // Stale second reply: reuse the same session CSRF id; expected_version=0 must 409 and keep first reply.
        $sa->request('POST', $detailPath.'/yanitla', [
            '_token' => $token,
            'expected_version' => '0',
            'expected_status' => 'awaiting',
            'reply_body' => self::STALE_REPLY,
        ]);
        self::assertResponseStatusCodeSame(409);
        self::assertSelectorExists('[data-testid="admin-support-error"]');
        self::assertStringNotContainsString(self::STALE_REPLY, (string) $sa->getResponse()->getContent());
        self::assertSelectorTextContains('[data-testid="admin-support-reply"]', 'sonuç sayfası');
        self::assertSame(['answered', 1, self::REPLY], $this->readTicketState($ticketId));

        $sa = $this->browser();
        $this->submitLogin($sa, 'support_admin_sa@example.com');
        $sa->request('GET', '/yonetim/bolum/destek?status=answered');
        self::assertSame('answered', $this->rowFor($sa->getCrawler(), $ticketId)->attr('data-status'));

        $ownerClient = $this->browser();
        $this->submitLogin($ownerClient, $owner->getEmail());
        $ownerClient->request('GET', '/destek/'.$ticketId);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-testid="support-status"]', 'Yanıtlandı');
        self::assertSelectorTextContains('[data-testid="support-reply"]', 'sonuç sayfası');
        $ownerHtml = (string) $ownerClient->getResponse()->getContent();
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; düzeltildi.<br />', $ownerHtml);
        self::assertStringNotContainsString('<script>alert(1)</script>', $ownerHtml);
        $ownerClient->request('GET', '/destek');
        self::assertSelectorTextSame('[data-testid="support-row-status"]', 'Yanıtlandı');

        $audits = $this->auditMetadata('support_ticket_replied');
        self::assertCount(1, $audits);
        foreach (array_merge($audits, $this->auditMetadata('support_ticket_created')) as $metadata) {
            self::assertStringNotContainsString('sonuç', $metadata);
            self::assertStringNotContainsString('alert', $metadata);
            self::assertStringNotContainsString(self::SUBJECT, $metadata);
            $decoded = json_decode($metadata, true, flags: \JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            $keys = array_keys($decoded);
            sort($keys);
            self::assertSame(['resource_id', 'resource_type', 'status'], $keys);
            self::assertSame($ticketId, $decoded['resource_id']);
        }
    }

    public function testReplyRejectsMissingCsrfAndInvalidExpectations(): void
    {
        $owner = $this->createUser('support_admin_guard_owner@example.com', UserRole::Student);
        $this->createUser('support_admin_guard_sa@example.com', UserRole::SuperAdmin);

        $ownerClient = $this->browser();
        $this->submitLogin($ownerClient, $owner->getEmail());
        $ticketId = $this->createTicket($ownerClient);
        $detailPath = '/yonetim/bolum/destek/'.$ticketId;
        $replyPath = $detailPath.'/yanitla';

        $sa = $this->browser();
        $this->submitLogin($sa, 'support_admin_guard_sa@example.com');
        $crawler = $sa->request('GET', $detailPath);
        self::assertResponseIsSuccessful();
        $token = (string) $crawler->filter('input[name="_token"]')->attr('value');
        $valid = [
            '_token' => $token,
            'expected_version' => '0',
            'expected_status' => 'awaiting',
            'reply_body' => 'Geçerli uzunlukta bir yanıt metni.',
        ];

        $withoutToken = $valid;
        unset($withoutToken['_token']);
        $sa->request('POST', $replyPath, $withoutToken);
        self::assertResponseStatusCodeSame(403);
        $sa->request('POST', $replyPath, array_merge($valid, ['_token' => 'gecersiz']));
        self::assertResponseStatusCodeSame(403);

        foreach ([
            'answered status' => ['expected_status' => 'answered'],
            'unknown status' => ['expected_status' => 'bilinmeyen'],
            'missing version' => ['expected_version' => ''],
            'negative version' => ['expected_version' => '-1'],
            'text version' => ['expected_version' => 'abc'],
            'short reply' => ['reply_body' => 'kısa'],
            'control char reply' => ['reply_body' => "Geçersiz \x07 karakter içeren yanıt"],
        ] as $case => $override) {
            $sa->request('POST', $replyPath, array_merge($valid, $override));
            self::assertResponseStatusCodeSame(422, $case);
            self::assertSelectorExists('[data-testid="admin-support-error"]', $case);
            self::assertSelectorExists('[data-testid="admin-support-reply-form"]', $case);
        }

        $sa->request('POST', $replyPath, array_merge($valid, ['expected_version' => '5']));
        self::assertResponseStatusCodeSame(409);
        self::assertSelectorExists('[data-testid="admin-support-error"]');

        $sa->request('POST', '/yonetim/bolum/destek/'.Uuid::v7()->toRfc4122().'/yanitla', $valid);
        self::assertResponseStatusCodeSame(404);
        $sa->request('GET', '/yonetim/bolum/destek/'.Uuid::v7()->toRfc4122());
        self::assertResponseStatusCodeSame(404);
        self::assertSame(['awaiting', 0, null], $this->readTicketState($ticketId));
        self::assertCount(0, $this->auditMetadata('support_ticket_replied'));
    }

    public function testNonSuperAdminRolesCannotReachSupportQueue(): void
    {
        // Rol bölümleri varsayılan açık; bu test bölüm kapalıyken eski kuralı sınar (31.12.2026).
        RoleSectionsTestHelper::close(static::getContainer(), UserRole::Moderator, StaffSection::Support);
        self::ensureKernelShutdown();
        $owner = $this->createUser('support_admin_role_owner@example.com', UserRole::Student);
        $ownerClient = $this->browser();
        $this->submitLogin($ownerClient, $owner->getEmail());
        $ticketId = $this->createTicket($ownerClient);
        $detailPath = '/yonetim/bolum/destek/'.$ticketId;

        $ownerClient->request('GET', '/yonetim/bolum/destek');
        self::assertResponseStatusCodeSame(403);
        $ownerClient->request('GET', $detailPath);
        self::assertResponseStatusCodeSame(403);

        foreach ([
            'support_admin_role_admin@example.com' => UserRole::Admin,
            'support_admin_role_mod@example.com' => UserRole::Moderator,
            'support_admin_role_teacher@example.com' => UserRole::Teacher,
        ] as $email => $role) {
            $this->createUser($email, $role);
            $client = $this->browser();
            $this->submitLogin($client, $email);
            $client->request('GET', '/yonetim/bolum/destek');
            self::assertResponseStatusCodeSame(403, $role->value);
            $client->request('GET', '/yonetim/bolum/destek?status=awaiting');
            self::assertResponseStatusCodeSame(403, $role->value);
            $client->request('GET', $detailPath);
            self::assertResponseStatusCodeSame(403, $role->value);
            $client->request('POST', $detailPath.'/yanitla', [
                '_token' => 'herhangi',
                'expected_version' => '0',
                'expected_status' => 'awaiting',
                'reply_body' => 'Yetkisiz rol yanıt denemesi metni.',
            ]);
            self::assertResponseStatusCodeSame(403, $role->value);
        }

        $anon = $this->browser();
        $anon->request('GET', '/yonetim/bolum/destek');
        self::assertResponseRedirects('/giris');
        $anon->request('GET', $detailPath);
        self::assertResponseRedirects('/giris');
        $anon->request('POST', $detailPath.'/yanitla', ['reply_body' => 'Anonim yanıt denemesi metni.']);
        self::assertResponseRedirects('/giris');

        self::assertSame(['awaiting', 0, null], $this->readTicketState($ticketId));
    }

    public function testAdminListPaginatesNewestFirst(): void
    {
        $owner = $this->createUser('support_admin_page_owner@example.com', UserRole::Student);
        $this->createUser('support_admin_page_sa@example.com', UserRole::SuperAdmin);
        $this->insertTickets($owner, 26);

        $sa = $this->browser();
        $this->submitLogin($sa, 'support_admin_page_sa@example.com');
        $sa->request('GET', '/yonetim/bolum/destek?status=answered');
        self::assertResponseIsSuccessful();
        $rows = $sa->getCrawler()->filter('[data-testid="admin-support-row"]');
        self::assertCount(25, $rows);
        self::assertStringContainsString('Sayfalama talebi 26', $rows->eq(0)->text());
        self::assertSelectorExists('a[href="/yonetim/bolum/destek?page=2&status=answered"]');

        $sa->request('GET', '/yonetim/bolum/destek?status=answered&page=2');
        self::assertResponseIsSuccessful();
        $rows = $sa->getCrawler()->filter('[data-testid="admin-support-row"]');
        self::assertGreaterThanOrEqual(1, $rows->count());
        self::assertMatchesRegularExpression('/Sayfalama talebi 1(?!\d)/', $rows->eq(0)->text());
    }

    private function rowFor(Crawler $crawler, string $ticketId): Crawler
    {
        return $crawler->filter('[data-testid="admin-support-row"]')->reduce(
            static fn (Crawler $row): bool => 1 === $row->filter('a[href="/yonetim/bolum/destek/'.$ticketId.'"]')->count(),
        );
    }

    private function createTicket(KernelBrowser $ownerClient): string
    {
        $crawler = $ownerClient->request('GET', '/destek/yeni');
        self::assertResponseIsSuccessful();
        $ownerClient->submit($crawler->selectButton('Talebi gönder')->form([
            'subject' => self::SUBJECT,
            'body' => self::BODY,
        ]));
        self::assertResponseStatusCodeSame(303);
        $location = (string) $ownerClient->getResponse()->headers->get('Location');
        self::assertMatchesRegularExpression('#^/destek/[0-9a-f-]{36}$#', $location);

        return substr($location, \strlen('/destek/'));
    }

    /**
     * Isolated DB read — never touch an active KernelBrowser container (createClient/shutdown races).
     *
     * @return array{0: string, 1: int, 2: string|null}
     */
    private function readTicketState(string $ticketId): array
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $row = $em->getConnection()->fetchAssociative(
            'SELECT status, version, reply_body FROM support_tickets WHERE id = ?',
            [Uuid::fromString($ticketId)->toBinary()],
        );
        self::ensureKernelShutdown();
        self::assertIsArray($row);
        $reply = $row['reply_body'];

        return [(string) $row['status'], (int) $row['version'], null === $reply ? null : (string) $reply];
    }

    /**
     * @return list<string>
     */
    private function auditMetadata(string $action): array
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $rows = $em->getConnection()->fetchFirstColumn(
            'SELECT metadata FROM security_audit_events WHERE action = ?',
            [$action],
        );
        self::ensureKernelShutdown();

        return array_map(static fn (mixed $value): string => (string) $value, $rows);
    }

    private function insertTickets(User $owner, int $count): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $conn = $em->getConnection();
        for ($i = 1; $i <= $count; ++$i) {
            $conn->insert('support_tickets', [
                'id' => Uuid::v7()->toBinary(),
                'owner_id' => $owner->getId()->toBinary(),
                'request_token' => Uuid::v4()->toRfc4122(),
                'subject' => 'Sayfalama talebi '.$i,
                'body' => 'Sayfalama için sentetik talep metni.',
                'status' => 'answered',
                'created_at' => \sprintf('2031-01-01 10:%02d:00', $i),
                'reply_body' => 'Sentetik yanıt metni.',
                'replied_at' => \sprintf('2031-01-01 11:%02d:00', $i),
                'version' => 1,
            ]);
        }
        self::ensureKernelShutdown();
    }

    private function browser(): KernelBrowser
    {
        self::ensureKernelShutdown();

        return static::createClient();
    }

    private function createUser(string $email, UserRole $role): User
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var UserFactory $factory */
        $factory = static::getContainer()->get(UserFactory::class);
        $initial = $role->isPrivilegedBootstrapRole() ? UserRole::Teacher : $role;
        $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', 'Ad', 'Destek', $initial);
        $user->markEmailVerified(new \DateTimeImmutable('2026-01-01 00:00:00'));
        $user->transitionTo(UserStatus::Active);
        if ($initial !== $role) {
            $user->addGlobalRole($role);
        }
        /** @var UserRepository $users */
        $users = static::getContainer()->get(UserRepository::class);
        $users->save($user);
        self::ensureKernelShutdown();

        return $user;
    }

    private function submitLogin(KernelBrowser $client, string $email): void
    {
        $crawler = $client->request('GET', '/giris');
        $client->submit($crawler->selectButton('Giriş yap')->form([
            '_username' => $email,
            '_password' => 'Guclu-Parola-123!',
        ]));
        $client->followRedirect();
    }

    private function cleanup(): void
    {
        try {
            self::ensureKernelShutdown();
            self::bootKernel();
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $conn = $em->getConnection();
            $schema = $conn->createSchemaManager();
            if ($schema->tablesExist(['user_notifications'])) {
                $conn->executeStatement("DELETE FROM user_notifications WHERE recipient_id IN (SELECT id FROM users WHERE normalized_email LIKE 'support_admin_%@example.com')");
            }
            if ($schema->tablesExist(['support_tickets'])) {
                $conn->executeStatement("DELETE FROM support_tickets WHERE owner_id IN (SELECT id FROM users WHERE normalized_email LIKE 'support_admin_%@example.com')");
            }
            if ($schema->tablesExist(['security_audit_events'])) {
                $conn->executeStatement("DELETE FROM security_audit_events WHERE action IN ('support_ticket_created', 'support_ticket_replied')");
            }
            if ($schema->tablesExist(['users'])) {
                $conn->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'support_admin_%@example.com'");
            }
            if ($conn->isConnected()) {
                $conn->close();
            }
            self::ensureKernelShutdown();
        } catch (\Throwable) {
        }
    }
}
