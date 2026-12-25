<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\UserRepository;
use App\Service\Support\SupportTicketText;
use App\Service\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

final class SupportTicketFlowTest extends WebTestCase
{
    private const SUBJECT = 'Ödeme sonrası erişim açılmadı';
    private const BODY = "Merhaba, <b>kalın</b> & \"tırnak\" denemesi.\nİkinci satır burada.";

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanup();
    }

    protected function tearDown(): void
    {
        $this->cleanup();
        parent::tearDown();
    }

    public function testAnonymousIsSentToLoginAndReturnsToCreateForm(): void
    {
        $owner = $this->createUser('support_flow_anon@example.com', UserRole::Student);

        $anon = $this->browser();
        $anon->request('GET', '/iletisim');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[href="/destek/yeni"][data-testid="contact-support-ticket-link"]');

        $anon->request('GET', '/destek');
        self::assertResponseRedirects('/giris');
        $anon->request('POST', '/destek/yeni', ['subject' => self::SUBJECT, 'body' => 'Anonim gönderim denemesi']);
        self::assertResponseRedirects('/giris');
        $anon->request('GET', '/destek/'.Uuid::v7()->toRfc4122());
        self::assertResponseRedirects('/giris');
        self::assertSame(0, $this->ticketCount());

        $anon->request('GET', '/destek/yeni');
        self::assertResponseRedirects('/giris');
        $crawler = $anon->request('GET', '/giris');
        $anon->submit($crawler->selectButton('Giriş yap')->form([
            '_username' => $owner->getEmail(),
            '_password' => 'Guclu-Parola-123!',
        ]));
        self::assertResponseRedirects('/destek/yeni');
        $anon->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Yeni destek talebi');
    }

    public function testOwnerCreatesReadsListsAndOtherUserSeesNothing(): void
    {
        $owner = $this->createUser('support_flow_owner@example.com', UserRole::Student);
        $other = $this->createUser('support_flow_other@example.com', UserRole::Student);

        $client = $this->browser();
        $this->submitLogin($client, $owner->getEmail());

        $client->request('GET', '/hesabim');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[href="/destek"][data-testid="account-support-link"]');

        $crawler = $client->request('GET', '/destek/yeni');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('[data-testid="support-warning"]', 'Parola, ödeme bilgisi veya başka kişilere ait özel bilgileri yazmayın.');
        $fieldNames = $crawler->filter('form[data-testid="support-form"] [name]')->extract(['name']);
        sort($fieldNames);
        self::assertSame(['_token', 'body', 'request_token', 'subject'], $fieldNames);

        $client->submit($crawler->selectButton('Talebi gönder')->form([
            'subject' => self::SUBJECT,
            'body' => self::BODY,
        ]));
        self::assertResponseStatusCodeSame(303);
        $showPath = (string) $client->getResponse()->headers->get('Location');
        self::assertMatchesRegularExpression('#^/destek/[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$#', $showPath);
        self::assertSame(1, $this->ticketCount());

        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorExists('[data-testid="support-flash"]');
        self::assertSelectorTextContains('[data-testid="support-subject"]', self::SUBJECT);
        self::assertSelectorTextSame('[data-testid="support-status"]', 'Yanıt bekliyor');
        self::assertSelectorExists('[data-testid="support-reply-empty"]');
        $html = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('&lt;b&gt;kalın&lt;/b&gt; &amp; &quot;tırnak&quot; denemesi.<br />', $html);
        self::assertStringNotContainsString('<b>kalın</b>', $html);

        $client->request('GET', '/destek');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorCount(1, '[data-testid="support-row"]');
        self::assertSelectorTextSame('[data-testid="support-row-status"]', 'Yanıt bekliyor');
        self::assertSelectorExists(\sprintf('a[href="%s"]', $showPath));

        $intruder = $this->browser();
        $this->submitLogin($intruder, $other->getEmail());
        $intruder->request('GET', '/destek');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="support-empty"]');
        self::assertSelectorNotExists('[data-testid="support-row"]');
        $intruder->request('GET', $showPath);
        self::assertResponseStatusCodeSame(404);
        self::assertStringNotContainsString(self::SUBJECT, (string) $intruder->getResponse()->getContent());
        $intruder->request('GET', '/destek/'.Uuid::v7()->toRfc4122());
        self::assertResponseStatusCodeSame(404);
    }

    public function testOwnerWritesAgainAfterTheAnswerAndClosesTheTicket(): void
    {
        $owner = $this->createUser('support_flow_thread@example.com', UserRole::Student);
        $sa = $this->createUser('support_flow_thread_sa@example.com', UserRole::SuperAdmin);
        $client = $this->browser();
        $this->submitLogin($client, $owner->getEmail());
        $crawler = $client->request('GET', '/destek/yeni');
        $client->submit($crawler->selectButton('Talebi gönder')->form(['subject' => self::SUBJECT, 'body' => self::BODY]));
        $showPath = (string) $client->getResponse()->headers->get('Location');
        $crawler = $client->request('GET', $showPath);
        self::assertSelectorNotExists('[data-testid="support-follow-up-form"]', 'Writing again waits for the first answer.');
        self::assertSelectorExists('[data-testid="support-close-form"]');

        $manager = static::getContainer()->get(\App\Service\Support\SupportTicketManager::class);
        self::assertInstanceOf(\App\Service\Support\SupportTicketManager::class, $manager);
        $ticketId = Uuid::fromString(substr($showPath, \strlen('/destek/')));
        $manager->reply($sa->getId(), $ticketId, 0, \App\Enum\SupportTicketStatus::Awaiting, 'Oturumu kapatıp yeniden dene lütfen.');

        $crawler = $client->request('GET', $showPath);
        $form = $crawler->filter('[data-testid="support-follow-up-form"]');
        self::assertCount(1, $form);
        $token = (string) $form->filter('input[name="_token"]')->attr('value');
        $client->request('POST', $showPath.'/yaz', ['_token' => 'bad', 'expected_version' => '1', 'message' => 'Hâlâ olmuyor, yardım eder misiniz?']);
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', $showPath.'/yaz', ['_token' => $token, 'expected_version' => '1', 'message' => 'Hâlâ olmuyor, yardım eder misiniz?']);
        self::assertResponseStatusCodeSame(303);
        $client->followRedirect();
        self::assertSelectorTextSame('[data-testid="support-status"]', 'Yanıt bekliyor');
        self::assertSelectorTextContains('[data-testid="support-message"]', 'Hâlâ olmuyor');

        $client->request('POST', $showPath.'/kapat', ['_token' => $token, 'expected_version' => '0']);
        $client->followRedirect();
        self::assertStringContainsString('güncellendi', (string) $client->getResponse()->getContent(), 'A stale close is a conflict.');
        $client->request('POST', $showPath.'/kapat', ['_token' => $token, 'expected_version' => '2']);
        $client->followRedirect();
        self::assertSelectorTextSame('[data-testid="support-status"]', 'Kapandı');
        self::assertSelectorExists('[data-testid="support-closed"]');
        self::assertSelectorNotExists('[data-testid="support-follow-up-form"]');
    }

    public function testDoubleSubmitCsrfValidationAndPagination(): void
    {
        $owner = $this->createUser('support_flow_retry@example.com', UserRole::Parent);
        $client = $this->browser();
        $this->submitLogin($client, $owner->getEmail());

        [$token, $requestToken] = $this->formTokens($client);
        $payload = [
            '_token' => $token,
            'request_token' => $requestToken,
            'subject' => self::SUBJECT,
            'body' => self::BODY,
        ];
        $client->request('POST', '/destek/yeni', $payload);
        self::assertResponseStatusCodeSame(303);
        $firstLocation = $client->getResponse()->headers->get('Location');
        $client->request('POST', '/destek/yeni', $payload);
        self::assertResponseStatusCodeSame(303);
        self::assertSame($firstLocation, $client->getResponse()->headers->get('Location'));
        self::assertSame(1, $this->ticketCount());
        $this->assertCreatedAuditCount(1);

        [, $requestToken] = $this->formTokens($client);
        $client->request('POST', '/destek/yeni', [
            'request_token' => $requestToken,
            'subject' => self::SUBJECT,
            'body' => self::BODY,
        ]);
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/destek/yeni', [
            '_token' => 'gecersiz-token',
            'request_token' => $requestToken,
            'subject' => self::SUBJECT,
            'body' => self::BODY,
        ]);
        self::assertResponseStatusCodeSame(403);

        foreach ([
            'empty subject' => ['subject' => '   ', 'error' => 'support-subject-error'],
            'short subject' => ['subject' => 'abc', 'error' => 'support-subject-error'],
            'long subject' => ['subject' => str_repeat('k', SupportTicketText::SUBJECT_MAX + 1), 'error' => 'support-subject-error'],
            'empty body' => ['body' => '', 'error' => 'support-body-error'],
            'long body' => ['body' => str_repeat('m', SupportTicketText::BODY_MAX + 1), 'error' => 'support-body-error'],
            'control char body' => ['body' => "Geçersiz \x07 karakter içeren mesaj", 'error' => 'support-body-error'],
            'bad request token' => ['request_token' => 'eksik', 'error' => 'support-form-error'],
        ] as $case => $override) {
            [$token, $requestToken] = $this->formTokens($client);
            $error = $override['error'];
            unset($override['error']);
            $client->request('POST', '/destek/yeni', array_merge([
                '_token' => $token,
                'request_token' => $requestToken,
                'subject' => 'Geçerli bir konu',
                'body' => 'Geçerli ve yeterince uzun bir mesaj.',
            ], $override));
            self::assertResponseStatusCodeSame(422, $case);
            self::assertSelectorExists('[data-testid="'.$error.'"]', $case);
        }
        self::assertSame(1, $this->ticketCount());

        $this->insertTickets($owner, 21);
        $client->request('GET', '/destek');
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(20, '[data-testid="support-row"]');
        self::assertSelectorTextContains('.support-list__subject', 'Sayfalama talebi 21');
        self::assertSelectorExists('a[href="/destek?page=2"]');
        $client->request('GET', '/destek?page=2');
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(2, '[data-testid="support-row"]');
        $client->request('GET', '/destek?page=99');
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(2, '[data-testid="support-row"]');
    }

    public function testSuspendedAndUnverifiedAccountsCannotUseTickets(): void
    {
        $unverified = $this->createUser('support_flow_unverified@example.com', UserRole::Student, verified: false);
        $suspended = $this->createUser('support_flow_suspended@example.com', UserRole::Student, status: UserStatus::Suspended);

        foreach ([$unverified, $suspended] as $account) {
            $client = $this->browser();
            $client->loginUser($account);
            $client->request('GET', '/destek');
            self::assertResponseStatusCodeSame(403);
            $client->request('GET', '/destek/yeni');
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', '/destek/yeni', [
                '_token' => 'gecersiz',
                'request_token' => Uuid::v4()->toRfc4122(),
                'subject' => self::SUBJECT,
                'body' => self::BODY,
            ]);
            self::assertResponseStatusCodeSame(403);
        }

        self::assertSame(0, $this->ticketCount());
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function formTokens(KernelBrowser $client): array
    {
        $crawler = $client->request('GET', '/destek/yeni');
        self::assertResponseIsSuccessful();

        return [
            (string) $crawler->filter('form[data-testid="support-form"] input[name="_token"]')->attr('value'),
            (string) $crawler->filter('form[data-testid="support-form"] input[name="request_token"]')->attr('value'),
        ];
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
                'status' => 'awaiting',
                'created_at' => \sprintf('2030-01-01 10:%02d:00', $i),
                'version' => 0,
            ]);
        }
        self::ensureKernelShutdown();
    }

    private function ticketCount(): int
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $count = (int) $em->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM support_tickets t INNER JOIN users u ON u.id = t.owner_id WHERE u.normalized_email LIKE 'support_flow_%@example.com' AND t.subject NOT LIKE 'Sayfalama talebi %'",
        );
        self::ensureKernelShutdown();

        return $count;
    }

    private function assertCreatedAuditCount(int $expected): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $rows = $em->getConnection()->fetchFirstColumn(
            "SELECT metadata FROM security_audit_events WHERE action = 'support_ticket_created'",
        );
        self::assertCount($expected, $rows);
        foreach ($rows as $metadata) {
            self::assertIsString($metadata);
            self::assertStringNotContainsString('kalın', $metadata);
            self::assertStringNotContainsString('Ödeme sonrası', $metadata);
        }
        self::ensureKernelShutdown();
    }

    private function browser(): KernelBrowser
    {
        self::ensureKernelShutdown();

        return static::createClient();
    }

    private function createUser(string $email, UserRole $role, bool $verified = true, UserStatus $status = UserStatus::Active): User
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var UserFactory $factory */
        $factory = static::getContainer()->get(UserFactory::class);
        $initial = $role->isPrivilegedBootstrapRole() ? UserRole::Teacher : $role;
        $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', 'Ad', 'Kullanici', $initial);
        if ($verified) {
            $user->markEmailVerified(new \DateTimeImmutable('2026-01-01 00:00:00'));
            $user->transitionTo(UserStatus::Active);
            if (UserStatus::Active !== $status) {
                $user->transitionTo($status);
            }
        }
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
                $conn->executeStatement("DELETE FROM user_notifications WHERE recipient_id IN (SELECT id FROM users WHERE normalized_email LIKE 'support_flow_%@example.com')");
            }
            if ($schema->tablesExist(['support_tickets'])) {
                $conn->executeStatement("DELETE FROM support_tickets WHERE owner_id IN (SELECT id FROM users WHERE normalized_email LIKE 'support_flow_%@example.com')");
            }
            if ($schema->tablesExist(['security_audit_events'])) {
                $conn->executeStatement("DELETE FROM security_audit_events WHERE action IN ('support_ticket_created', 'support_ticket_replied', 'support_ticket_followed_up', 'support_ticket_closed')");
            }
            if ($schema->tablesExist(['users'])) {
                $conn->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'support_flow_%@example.com'");
            }
            if ($conn->isConnected()) {
                $conn->close();
            }
            self::ensureKernelShutdown();
        } catch (\Throwable) {
        }
    }
}
