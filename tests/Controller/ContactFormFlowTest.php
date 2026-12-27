<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\UserRepository;
use App\Service\UserFactory;
use App\Tests\Support\UniqueClientIp;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

final class ContactFormFlowTest extends WebTestCase
{
    private const NAME = 'Ayşe Ziyaretçi';
    private const EMAIL = 'contact_guest@example.com';
    private const SUBJECT = 'Kayıt sonrası giriş yapamıyorum';
    private const BODY = 'Doğrulama e-postasındaki bağlantı süresi dolmuş görünüyor.';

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

    public function testAnonymousContactFormQueueSpamAndClose(): void
    {
        $this->createUser('contact_form_sa@example.com', UserRole::SuperAdmin);
        $admin = $this->createUser('contact_form_admin@example.com', UserRole::Admin);
        $student = $this->createUser('contact_form_student@example.com', UserRole::Student);

        $anon = $this->browser();
        $anon->setServerParameter('REMOTE_ADDR', UniqueClientIp::next());
        $crawler = $anon->request('GET', '/iletisim');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorExists('[data-testid="contact-form"]');
        self::assertSelectorExists('a[href="/destek/yeni"][data-testid="contact-support-ticket-link"]');
        self::assertSelectorNotExists('[data-testid="turnstile-widget"]');
        self::assertStringNotContainsString(self::EMAIL, (string) $anon->getResponse()->getContent());

        $anon->request('POST', '/iletisim', [
            '_token' => 'bad',
            'name' => self::NAME,
            'email' => self::EMAIL,
            'subject' => self::SUBJECT,
            'body' => self::BODY,
            'request_token' => Uuid::v4()->toRfc4122(),
        ]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->guestTicketCount());

        $token = (string) $crawler->filter('[data-testid="contact-form"] input[name="_token"]')->attr('value');
        $requestToken = (string) $crawler->filter('[data-testid="contact-form"] input[name="request_token"]')->attr('value');
        $anon->request('POST', '/iletisim', [
            '_token' => $token,
            'name' => 'A',
            'email' => 'not-an-email',
            'subject' => 'Kısa',
            'body' => 'kısa',
            'request_token' => $requestToken,
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('[data-testid="contact-name-error"]');
        self::assertSame(0, $this->guestTicketCount());

        $anon->disableReboot();
        $crawler = $anon->request('GET', '/iletisim');
        $token = (string) $crawler->filter('[data-testid="contact-form"] input[name="_token"]')->attr('value');
        $requestToken = (string) $crawler->filter('[data-testid="contact-form"] input[name="request_token"]')->attr('value');
        $anon->request('POST', '/iletisim', [
            '_token' => $token,
            'name' => self::NAME,
            'email' => self::EMAIL,
            'subject' => self::SUBJECT,
            'body' => self::BODY,
            'request_token' => $requestToken,
        ]);
        self::assertResponseRedirects('/iletisim');
        $anon->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Mesajın alındı');
        self::assertSame(1, $this->guestTicketCount());
        $ticketId = $this->guestTicketId();

        $anon->request('POST', '/iletisim', [
            '_token' => $token,
            'name' => self::NAME,
            'email' => self::EMAIL,
            'subject' => self::SUBJECT,
            'body' => self::BODY,
            'request_token' => $requestToken,
        ]);
        self::assertResponseRedirects('/iletisim');
        self::assertSame(1, $this->guestTicketCount());

        $anon->request('GET', '/destek/'.$ticketId);
        self::assertResponseRedirects('/giris');

        $studentClient = $this->browser();
        $this->submitLogin($studentClient, $student->getEmail());
        $studentClient->request('GET', '/iletisim');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-testid="contact-form"]');
        $studentClient->request('GET', '/yonetim/bolum/destek');
        self::assertResponseStatusCodeSame(403);

        $adminClient = $this->browser();
        $this->submitLogin($adminClient, $admin->getEmail());
        $adminClient->request('GET', '/yonetim/bolum/destek/'.$ticketId);
        self::assertResponseStatusCodeSame(403);

        $sa = $this->browser();
        $this->submitLogin($sa, 'contact_form_sa@example.com');
        $sa->request('GET', '/yonetim/bolum/destek');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="admin-support-filter-spam"]');
        self::assertStringContainsString(self::SUBJECT, (string) $sa->getResponse()->getContent());
        self::assertStringContainsString(self::EMAIL, (string) $sa->getResponse()->getContent());

        $sa->disableReboot();
        $detail = $sa->request('GET', '/yonetim/bolum/destek/'.$ticketId);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-testid="admin-support-owner-email"]', self::EMAIL);
        self::assertSelectorTextContains('[data-testid="admin-support-guest-name"]', self::NAME);
        self::assertSelectorExists('[data-testid="admin-support-reply-form"]');
        self::assertSelectorExists('[data-testid="admin-support-spam-form"]');
        self::assertSelectorExists('[data-testid="admin-support-close-form"]');

        $spamToken = (string) $detail->filter('[data-testid="admin-support-spam-form"] input[name="_token"]')->attr('value');
        $version = (string) $detail->filter('[data-testid="admin-support-spam-form"] input[name="expected_version"]')->attr('value');
        $sa->request('POST', '/yonetim/bolum/destek/'.$ticketId.'/spam', [
            '_token' => $spamToken,
            'expected_version' => $version,
        ]);
        self::assertResponseRedirects('/yonetim/bolum/destek/'.$ticketId);
        $sa->followRedirect();
        self::assertSelectorExists('[data-testid="admin-support-spam-note"]');
        self::assertSelectorNotExists('[data-testid="admin-support-reply-form"]');

        $sa->request('GET', '/yonetim/bolum/destek');
        self::assertStringNotContainsString(self::SUBJECT, (string) $sa->getResponse()->getContent());
        $sa->request('GET', '/yonetim/bolum/destek?status=spam');
        self::assertStringContainsString(self::SUBJECT, (string) $sa->getResponse()->getContent());

        $restore = $sa->request('GET', '/yonetim/bolum/destek/'.$ticketId);
        $restoreToken = (string) $restore->filter('[data-testid="admin-support-spam-form"] input[name="_token"]')->attr('value');
        $restoreVersion = (string) $restore->filter('[data-testid="admin-support-spam-form"] input[name="expected_version"]')->attr('value');
        $sa->request('POST', '/yonetim/bolum/destek/'.$ticketId.'/spam', [
            '_token' => $restoreToken,
            'expected_version' => $restoreVersion,
            'outcome' => 'restore',
        ]);
        self::assertResponseRedirects('/yonetim/bolum/destek/'.$ticketId);
        $afterRestore = $sa->followRedirect();
        self::assertSelectorExists('[data-testid="admin-support-reply-form"]');

        $closeToken = (string) $afterRestore->filter('[data-testid="admin-support-close-form"] input[name="_token"]')->attr('value');
        $closeVersion = (string) $afterRestore->filter('[data-testid="admin-support-close-form"] input[name="expected_version"]')->attr('value');
        $sa->request('POST', '/yonetim/bolum/destek/'.$ticketId.'/kapat', [
            '_token' => $closeToken,
            'expected_version' => $closeVersion,
        ]);
        self::assertResponseRedirects('/yonetim/bolum/destek/'.$ticketId);
        $sa->followRedirect();
        self::assertSelectorTextContains('[data-testid="admin-support-status"]', 'Kapandı');
        self::assertSelectorNotExists('[data-testid="admin-support-close-form"]');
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
        $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', 'Ad', 'Kullanici', $initial);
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

    private function guestTicketCount(): int
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $count = (int) $em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM support_tickets WHERE guest_email = :email',
            ['email' => self::EMAIL],
        );
        self::ensureKernelShutdown();

        return $count;
    }

    private function guestTicketId(): string
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $raw = $em->getConnection()->fetchOne(
            'SELECT id FROM support_tickets WHERE guest_email = :email LIMIT 1',
            ['email' => self::EMAIL],
        );
        self::ensureKernelShutdown();
        self::assertIsString($raw);
        self::assertSame(16, \strlen($raw));

        return Uuid::fromBinary($raw)->toRfc4122();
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
            if ($schema->tablesExist(['support_ticket_messages', 'support_tickets'])) {
                $conn->executeStatement("DELETE FROM support_ticket_messages WHERE ticket_id IN (SELECT id FROM support_tickets WHERE guest_email = 'contact_guest@example.com')");
                $conn->executeStatement("DELETE FROM support_tickets WHERE guest_email = 'contact_guest@example.com'");
            }
            if ($schema->tablesExist(['security_audit_events'])) {
                $conn->executeStatement("DELETE FROM security_audit_events WHERE action IN ('support_ticket_created', 'support_ticket_replied', 'support_ticket_closed', 'support_ticket_marked_spam', 'support_ticket_spam_restored')");
            }
            if ($schema->tablesExist(['users'])) {
                $conn->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'contact_form_%@example.com'");
            }
            if ($conn->isConnected()) {
                $conn->close();
            }
            self::ensureKernelShutdown();
        } catch (\Throwable) {
        }
    }
}
