<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\UserRepository;
use App\Service\Feedback\FeedbackText;
use App\Service\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Uid\Uuid;

final class FeedbackFlowTest extends WebTestCase
{
    private const SUBJECT = 'Konu anlatımında arama önerisi';
    private const BODY = "Merhaba, <b>kalın</b> & \"tırnak\" denemesi.\nİkinci satır burada.";
    private const SHOW_PATH = '#^/geri-bildirim/[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$#';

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
        $owner = $this->createUser('feedback_flow_anon@example.com', UserRole::Student);

        $anon = $this->browser();
        $anon->request('GET', '/iletisim');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[href="/destek/yeni"][data-testid="contact-support-ticket-link"]');
        self::assertSelectorExists('a[href="/geri-bildirim/yeni"][data-testid="contact-feedback-link"]');
        self::assertSelectorTextContains('[data-testid="contact-feedback-link"]', 'Geri bildirim gönder');

        $anon->request('GET', '/geri-bildirim');
        self::assertResponseRedirects('/giris');
        $anon->request('POST', '/geri-bildirim/yeni', ['type' => 'suggestion', 'subject' => self::SUBJECT, 'body' => 'Anonim gönderim denemesi']);
        self::assertResponseRedirects('/giris');
        $anon->request('GET', '/geri-bildirim/'.Uuid::v7()->toRfc4122());
        self::assertResponseRedirects('/giris');
        self::assertSame(0, $this->feedbackCount());

        $anon->request('GET', '/geri-bildirim/yeni');
        self::assertResponseRedirects('/giris');
        $crawler = $anon->request('GET', '/giris');
        $anon->submit($crawler->selectButton('Giriş yap')->form([
            '_username' => $owner->getEmail(),
            '_password' => 'Guclu-Parola-123!',
        ]));
        self::assertResponseRedirects('/geri-bildirim/yeni');
        $anon->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Geri bildirim gönder');
    }

    public function testOwnerCreatesReadsListsAndOtherUserSeesNothing(): void
    {
        $owner = $this->createUser('feedback_flow_owner@example.com', UserRole::Student);
        $other = $this->createUser('feedback_flow_other@example.com', UserRole::Student);

        $client = $this->browser();
        $this->submitLogin($client, $owner->getEmail());

        $client->request('GET', '/hesabim');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[href="/geri-bildirim"][data-testid="account-feedback-link"]');
        self::assertSelectorExists('a[href="/destek"][data-testid="account-support-link"]');

        $crawler = $client->request('GET', '/geri-bildirim/yeni');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('[data-testid="feedback-warning"]', 'Parola, ödeme bilgisi veya başka kişilere ait özel bilgileri yazmayın.');
        self::assertSelectorTextContains('[data-testid="feedback-reply-note"]', 'Geri bildirimlere yanıt verilmez');
        self::assertSelectorExists('a[href="/destek/yeni"][data-testid="feedback-support-link"]');
        $fieldNames = $crawler->filter('form[data-testid="feedback-form"] [name]')->extract(['name']);
        sort($fieldNames);
        self::assertSame(['_token', 'body', 'request_token', 'subject', 'type'], $fieldNames);
        $options = $crawler->filter('select[name="type"] option')->extract(['value']);
        self::assertSame(['', 'suggestion', 'issue'], $options);

        $client->submit($crawler->selectButton('Geri bildirimi gönder')->form([
            'type' => 'suggestion',
            'subject' => self::SUBJECT,
            'body' => self::BODY,
        ]));
        self::assertResponseStatusCodeSame(303);
        $showPath = (string) $client->getResponse()->headers->get('Location');
        self::assertMatchesRegularExpression(self::SHOW_PATH, $showPath);
        self::assertSame(1, $this->feedbackCount());

        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorExists('[data-testid="feedback-flash"]');
        self::assertSelectorTextContains('[data-testid="feedback-subject"]', self::SUBJECT);
        self::assertSelectorTextSame('[data-testid="feedback-kind"]', 'Geri bildirim · Öneri');
        self::assertSelectorTextSame('[data-testid="feedback-status"]', 'Alındı');
        self::assertSelectorExists('[data-testid="feedback-no-reply"]');
        $html = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('&lt;b&gt;kalın&lt;/b&gt; &amp; &quot;tırnak&quot; denemesi.<br />', $html);
        self::assertStringNotContainsString('<b>kalın</b>', $html);

        $client->request('GET', '/geri-bildirim');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorCount(1, '[data-testid="feedback-row"]');
        self::assertSelectorTextSame('[data-testid="feedback-row-status"]', 'Alındı');
        self::assertSelectorTextContains('[data-testid="feedback-row-kind"]', 'Öneri');
        self::assertSelectorExists(\sprintf('a[href="%s"]', $showPath));

        $client->request('GET', '/destek');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="support-empty"]');
        self::assertSelectorNotExists(\sprintf('a[href="%s"]', $showPath));

        $intruder = $this->browser();
        $this->submitLogin($intruder, $other->getEmail());
        $intruder->request('GET', '/geri-bildirim');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="feedback-empty"]');
        self::assertSelectorNotExists('[data-testid="feedback-row"]');
        $intruder->request('GET', $showPath);
        self::assertResponseStatusCodeSame(404);
        self::assertStringNotContainsString(self::SUBJECT, (string) $intruder->getResponse()->getContent());
        $intruder->request('GET', '/geri-bildirim/'.Uuid::v7()->toRfc4122());
        self::assertResponseStatusCodeSame(404);
    }

    public function testDoubleSubmitCsrfAndValidation(): void
    {
        $owner = $this->createUser('feedback_flow_retry@example.com', UserRole::Parent);
        $client = $this->browser();
        $this->submitLogin($client, $owner->getEmail());

        [$token, $requestToken] = $this->formTokens($client);
        $payload = [
            '_token' => $token,
            'request_token' => $requestToken,
            'type' => 'issue',
            'subject' => self::SUBJECT,
            'body' => self::BODY,
        ];
        $client->request('POST', '/geri-bildirim/yeni', $payload);
        self::assertResponseStatusCodeSame(303);
        $firstLocation = $client->getResponse()->headers->get('Location');
        $client->request('POST', '/geri-bildirim/yeni', $payload);
        self::assertResponseStatusCodeSame(303);
        self::assertSame($firstLocation, $client->getResponse()->headers->get('Location'));
        self::assertSame(1, $this->feedbackCount());
        $this->assertCreatedAuditCount(1);

        [, $requestToken] = $this->formTokens($client);
        $withoutCsrf = array_merge($payload, ['request_token' => $requestToken]);
        unset($withoutCsrf['_token']);
        $client->request('POST', '/geri-bildirim/yeni', $withoutCsrf);
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/geri-bildirim/yeni', array_merge($withoutCsrf, ['_token' => 'gecersiz-token']));
        self::assertResponseStatusCodeSame(403);

        foreach ([
            'missing type' => ['type' => '', 'error' => 'feedback-type-error'],
            'unknown type' => ['type' => 'praise', 'error' => 'feedback-type-error'],
            'empty subject' => ['subject' => '   ', 'error' => 'feedback-subject-error'],
            'short subject' => ['subject' => 'abc', 'error' => 'feedback-subject-error'],
            'long subject' => ['subject' => str_repeat('k', FeedbackText::SUBJECT_MAX + 1), 'error' => 'feedback-subject-error'],
            'empty body' => ['body' => '', 'error' => 'feedback-body-error'],
            'short body' => ['body' => 'kısa', 'error' => 'feedback-body-error'],
            'long body' => ['body' => str_repeat('m', FeedbackText::BODY_MAX + 1), 'error' => 'feedback-body-error'],
            'control char body' => ['body' => "Geçersiz \x07 karakter içeren mesaj", 'error' => 'feedback-body-error'],
            'bad request token' => ['request_token' => 'eksik', 'error' => 'feedback-form-error'],
        ] as $case => $override) {
            [$token, $requestToken] = $this->formTokens($client);
            $error = $override['error'];
            unset($override['error']);
            $client->request('POST', '/geri-bildirim/yeni', array_merge([
                '_token' => $token,
                'request_token' => $requestToken,
                'type' => 'suggestion',
                'subject' => 'Geçerli bir konu',
                'body' => 'Geçerli ve yeterince uzun bir mesaj.',
            ], $override));
            self::assertResponseStatusCodeSame(422, $case);
            self::assertSelectorExists('[data-testid="'.$error.'"]', $case);
        }
        self::assertSame(1, $this->feedbackCount());
        $this->assertCreatedAuditCount(1);
    }

    public function testRateLimitReturns429AndDoesNotBlockSupportTickets(): void
    {
        $owner = $this->createUser('feedback_flow_limit@example.com', UserRole::Student);

        self::ensureKernelShutdown();
        self::bootKernel();
        $limiter = static::getContainer()->get('limiter.feedback_create');
        self::assertInstanceOf(RateLimiterFactory::class, $limiter);
        $bucket = $limiter->create($owner->getId()->toRfc4122());
        while ($bucket->consume(1)->isAccepted()) {
        }
        self::ensureKernelShutdown();

        $client = $this->browser();
        $this->submitLogin($client, $owner->getEmail());
        [$token, $requestToken] = $this->formTokens($client);
        $client->request('POST', '/geri-bildirim/yeni', [
            '_token' => $token,
            'request_token' => $requestToken,
            'type' => 'issue',
            'subject' => self::SUBJECT,
            'body' => self::BODY,
        ]);
        self::assertResponseStatusCodeSame(429);
        self::assertSelectorExists('[data-testid="feedback-form-error"]');
        self::assertSame(0, $this->feedbackCount());

        $client = $this->browser();
        $this->submitLogin($client, $owner->getEmail());
        $crawler = $client->request('GET', '/destek/yeni');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[href="/geri-bildirim/yeni"]');
        $client->submit($crawler->selectButton('Talebi gönder')->form([
            'subject' => 'Ayrı limitli destek talebi',
            'body' => 'Geri bildirim limiti destek talebini engellememeli.',
        ]));
        self::assertResponseStatusCodeSame(303);
        self::assertMatchesRegularExpression('#^/destek/[0-9a-f-]{36}$#', (string) $client->getResponse()->headers->get('Location'));
    }

    public function testSuspendedAndUnverifiedAccountsCannotUseFeedback(): void
    {
        $unverified = $this->createUser('feedback_flow_unverified@example.com', UserRole::Student, verified: false);
        $suspended = $this->createUser('feedback_flow_suspended@example.com', UserRole::Student, status: UserStatus::Suspended);

        foreach ([$unverified, $suspended] as $account) {
            $client = $this->browser();
            $client->loginUser($account);
            $client->request('GET', '/geri-bildirim');
            self::assertResponseStatusCodeSame(403);
            $client->request('GET', '/geri-bildirim/yeni');
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', '/geri-bildirim/yeni', [
                '_token' => 'gecersiz',
                'request_token' => Uuid::v4()->toRfc4122(),
                'type' => 'suggestion',
                'subject' => self::SUBJECT,
                'body' => self::BODY,
            ]);
            self::assertResponseStatusCodeSame(403);
        }

        self::assertSame(0, $this->feedbackCount());
    }

    public function testOwnerNeverSeesSpamMark(): void
    {
        $owner = $this->createUser('feedback_flow_spam@example.com', UserRole::Student);
        $client = $this->browser();
        $this->submitLogin($client, $owner->getEmail());
        $crawler = $client->request('GET', '/geri-bildirim/yeni');
        $client->submit($crawler->selectButton('Geri bildirimi gönder')->form([
            'type' => 'issue',
            'subject' => self::SUBJECT,
            'body' => self::BODY,
        ]));
        self::assertResponseStatusCodeSame(303);
        $showPath = (string) $client->getResponse()->headers->get('Location');
        $id = substr($showPath, \strlen('/geri-bildirim/'));

        foreach (['new' => 'Alındı', 'reviewed' => 'İncelendi'] as $before => $label) {
            $this->setStatus($id, 'spam', $before);
            $client = $this->browser();
            $this->submitLogin($client, $owner->getEmail());

            $crawler = $client->request('GET', $showPath);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextSame('[data-testid="feedback-status"]', $label);
            self::assertSelectorTextSame('[data-testid="feedback-kind"]', 'Geri bildirim · Sorun bildirimi');
            self::assertStringNotContainsStringIgnoringCase('spam', $crawler->filter('[data-testid="feedback-page"]')->text());

            $crawler = $client->request('GET', '/geri-bildirim');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextSame('[data-testid="feedback-row-status"]', $label);
            self::assertStringNotContainsStringIgnoringCase('spam', $crawler->filter('[data-testid="feedback-page"]')->text());
            self::assertStringNotContainsString('data-status="spam"', (string) $client->getResponse()->getContent());
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function formTokens(KernelBrowser $client): array
    {
        $crawler = $client->request('GET', '/geri-bildirim/yeni');
        self::assertResponseIsSuccessful();

        return [
            (string) $crawler->filter('form[data-testid="feedback-form"] input[name="_token"]')->attr('value'),
            (string) $crawler->filter('form[data-testid="feedback-form"] input[name="request_token"]')->attr('value'),
        ];
    }

    private function setStatus(string $id, string $status, ?string $before): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->getConnection()->executeStatement(
            'UPDATE feedback_submissions SET status = :status, status_before_spam = :before, version = version + 1 WHERE id = :id',
            ['status' => $status, 'before' => $before, 'id' => Uuid::fromString($id)->toBinary()],
        );
        self::ensureKernelShutdown();
    }

    private function feedbackCount(): int
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $count = (int) $em->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM feedback_submissions f INNER JOIN users u ON u.id = f.owner_id WHERE u.normalized_email LIKE 'feedback_flow_%@example.com'",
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
            "SELECT metadata FROM security_audit_events WHERE action = 'feedback_created'",
        );
        self::assertCount($expected, $rows);
        foreach ($rows as $metadata) {
            self::assertIsString($metadata);
            self::assertStringNotContainsString('kalın', $metadata);
            self::assertStringNotContainsString('arama önerisi', $metadata);
            $decoded = json_decode($metadata, true, flags: \JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            $keys = array_keys($decoded);
            sort($keys);
            self::assertSame(['resource_id', 'resource_type', 'status'], $keys);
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
            if ($schema->tablesExist(['feedback_submissions'])) {
                $conn->executeStatement("DELETE FROM feedback_submissions WHERE owner_id IN (SELECT id FROM users WHERE normalized_email LIKE 'feedback_flow_%@example.com')");
            }
            if ($schema->tablesExist(['support_tickets'])) {
                $conn->executeStatement("DELETE FROM support_tickets WHERE owner_id IN (SELECT id FROM users WHERE normalized_email LIKE 'feedback_flow_%@example.com')");
            }
            if ($schema->tablesExist(['security_audit_events'])) {
                $conn->executeStatement("DELETE FROM security_audit_events WHERE action IN ('feedback_created', 'feedback_reviewed', 'feedback_marked_spam', 'feedback_spam_restored', 'support_ticket_created')");
            }
            if ($schema->tablesExist(['users'])) {
                $conn->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'feedback_flow_%@example.com'");
            }
            if ($conn->isConnected()) {
                $conn->close();
            }
            self::ensureKernelShutdown();
        } catch (\Throwable) {
        }
    }
}
