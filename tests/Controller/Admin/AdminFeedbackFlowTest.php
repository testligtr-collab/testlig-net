<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Entity\User;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\UserRepository;
use App\Service\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Uid\Uuid;

final class AdminFeedbackFlowTest extends WebTestCase
{
    private const QUEUE = '/yonetim/bolum/destek/geri-bildirim';
    private const SUBJECT = 'Deneme sınavı ekranı önerisi';
    private const BODY = 'Süre sayacı <i>daha</i> görünür olabilir; gizli geri bildirim metni.';
    private const TICKET_SUBJECT = 'Destek talebi regresyon konusu';
    private const TICKET_BODY = 'Destek talebi regresyon metni yeterince uzun.';
    private const TICKET_REPLY = 'Destek yanıtı regresyon metni yeterince uzun.';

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

    public function testSuperAdminReviewsMarksSpamAndRestores(): void
    {
        $owner = $this->createUser('feedback_admin_owner@example.com', UserRole::Student);
        $this->createUser('feedback_admin_sa@example.com', UserRole::SuperAdmin);

        $ownerClient = $this->browser();
        $this->submitLogin($ownerClient, $owner->getEmail());
        $feedbackId = $this->createFeedback($ownerClient);
        $detailPath = self::QUEUE.'/'.$feedbackId;
        $transitionPath = $detailPath.'/durum';

        $sa = $this->browser();
        $this->submitLogin($sa, 'feedback_admin_sa@example.com');
        $sa->disableReboot();

        $sa->request('GET', '/yonetim/bolum/destek');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[href="'.self::QUEUE.'"][data-testid="admin-support-feedback-link"]');
        self::assertSelectorNotExists('#panel-sidebar a[href^="'.self::QUEUE.'"]');
        self::assertSelectorExists('[data-testid="admin-support-filters"]');

        $sa->request('GET', self::QUEUE);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('h1', 'Geri bildirimler');
        self::assertSelectorExists('#panel-sidebar a[href="/yonetim/bolum/destek"][aria-current="page"]');
        self::assertSelectorNotExists('#panel-sidebar a[href^="'.self::QUEUE.'"]');
        self::assertSelectorExists('[data-testid="admin-feedback-filter-new"][aria-current="page"]');
        $row = $this->rowFor($sa->getCrawler(), $feedbackId);
        self::assertCount(1, $row);
        self::assertSame('new', $row->attr('data-status'));
        self::assertStringContainsString(self::SUBJECT, $row->text());
        self::assertStringContainsString('Öneri', $row->text());
        self::assertStringNotContainsString('daha</i>', (string) $sa->getResponse()->getContent());

        $this->assertListed($sa, ['new' => 1, 'reviewed' => 0, 'spam' => 0, 'all' => 1], $feedbackId);
        $sa->request('GET', self::QUEUE.'?status=bilinmeyen');
        self::assertResponseStatusCodeSame(404);

        $crawler = $sa->request('GET', $detailPath);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('[data-testid="admin-feedback-subject"]', self::SUBJECT);
        self::assertSelectorTextContains('[data-testid="admin-feedback-status"]', 'Yeni');
        self::assertSelectorTextContains('[data-testid="admin-feedback-type"]', 'Öneri');
        self::assertSelectorTextSame('[data-testid="admin-feedback-owner-email"]', $owner->getEmail());
        self::assertStringContainsString('&lt;i&gt;daha&lt;/i&gt;', (string) $sa->getResponse()->getContent());
        self::assertSelectorExists('[data-testid="admin-feedback-review-form"]');
        self::assertSelectorExists('[data-testid="admin-feedback-spam-form"]');
        self::assertSelectorNotExists('[data-testid="admin-feedback-restore-form"]');
        $this->assertFormState($crawler, 'admin-feedback-review-form', '0', 'new', 'reviewed');
        $this->assertFormState($crawler, 'admin-feedback-spam-form', '0', 'new', 'spam');
        $sa->request('GET', $detailPath);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="admin-feedback-status"]', 'Yeni');

        $token = (string) $sa->getCrawler()->filter('[data-testid="admin-feedback-review-form"] input[name="_token"]')->attr('value');
        $review = ['_token' => $token, 'expected_version' => '0', 'expected_status' => 'new', 'target_status' => 'reviewed'];
        $sa->request('POST', $transitionPath, $review);
        self::assertResponseRedirects($detailPath, 303);
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        $crawler = $sa->followRedirect();
        self::assertSelectorTextContains('[data-testid="admin-feedback-status"]', 'İncelendi');
        self::assertSelectorNotExists('[data-testid="admin-feedback-review-form"]');
        $this->assertFormState($crawler, 'admin-feedback-spam-form', '1', 'reviewed', 'spam');

        $sa->request('POST', $transitionPath, $review);
        self::assertResponseRedirects($detailPath, 303);
        $sa->followRedirect();
        self::assertStringContainsString('zaten incelenmişti', (string) $sa->getResponse()->getContent());
        $this->assertListed($sa, ['new' => 0, 'reviewed' => 1, 'spam' => 0, 'all' => 1], $feedbackId);

        $sa->request('POST', $transitionPath, ['_token' => $token, 'expected_version' => '1', 'expected_status' => 'reviewed', 'target_status' => 'spam']);
        self::assertResponseRedirects($detailPath, 303);
        $crawler = $sa->followRedirect();
        self::assertSelectorTextContains('[data-testid="admin-feedback-status"]', 'Spam');
        self::assertSelectorTextContains('[data-testid="admin-feedback-spam-note"]', 'İncelendi');
        self::assertSelectorNotExists('[data-testid="admin-feedback-spam-form"]');
        $this->assertFormState($crawler, 'admin-feedback-restore-form', '2', 'spam', 'reviewed');
        $this->assertListed($sa, ['new' => 0, 'reviewed' => 0, 'spam' => 1, 'all' => 0], $feedbackId);

        $sa->request('POST', $transitionPath, ['_token' => $token, 'expected_version' => '1', 'expected_status' => 'spam', 'target_status' => 'reviewed']);
        self::assertResponseStatusCodeSame(409);
        self::assertSelectorExists('[data-testid="admin-feedback-error"]');
        self::assertSelectorTextContains('[data-testid="admin-feedback-status"]', 'Spam');

        self::assertSame(['spam', 'reviewed', 2], $this->readState($feedbackId));

        $ownerClient = $this->browser();
        $this->submitLogin($ownerClient, $owner->getEmail());
        $crawler = $ownerClient->request('GET', '/geri-bildirim/'.$feedbackId);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-testid="feedback-status"]', 'İncelendi');
        self::assertStringNotContainsStringIgnoringCase('spam', $crawler->filter('[data-testid="feedback-page"]')->text());

        $sa = $this->browser();
        $this->submitLogin($sa, 'feedback_admin_sa@example.com');
        $sa->disableReboot();
        $crawler = $sa->request('GET', $detailPath);
        self::assertResponseIsSuccessful();
        $token = (string) $crawler->filter('[data-testid="admin-feedback-restore-form"] input[name="_token"]')->attr('value');
        $sa->request('POST', $transitionPath, ['_token' => $token, 'expected_version' => '2', 'expected_status' => 'spam', 'target_status' => 'reviewed']);
        self::assertResponseRedirects($detailPath, 303);
        $crawler = $sa->followRedirect();
        self::assertSelectorTextContains('[data-testid="admin-feedback-status"]', 'İncelendi');
        self::assertSelectorNotExists('[data-testid="admin-feedback-spam-note"]');
        $this->assertFormState($crawler, 'admin-feedback-spam-form', '3', 'reviewed', 'spam');
        $this->assertListed($sa, ['new' => 0, 'reviewed' => 1, 'spam' => 0, 'all' => 1], $feedbackId);

        self::assertSame(['reviewed', null, 3], $this->readState($feedbackId));

        foreach ([
            'feedback_created' => 'new',
            'feedback_reviewed' => 'reviewed',
            'feedback_marked_spam' => 'spam',
            'feedback_spam_restored' => 'reviewed',
        ] as $action => $status) {
            $audits = $this->auditMetadata($action);
            self::assertCount(1, $audits, $action);
            $metadata = $audits[0];
            self::assertStringNotContainsString(self::SUBJECT, $metadata);
            self::assertStringNotContainsString('gizli', $metadata);
            self::assertStringNotContainsString('feedback_admin_', $metadata);
            $decoded = json_decode($metadata, true, flags: \JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            $keys = array_keys($decoded);
            sort($keys);
            self::assertSame(['resource_id', 'resource_type', 'status'], $keys);
            self::assertSame('feedback', $decoded['resource_type']);
            self::assertSame($feedbackId, $decoded['resource_id']);
            self::assertSame($status, $decoded['status']);
        }
    }

    public function testTransitionRejectsMissingCsrfAndInvalidExpectations(): void
    {
        $owner = $this->createUser('feedback_admin_guard_owner@example.com', UserRole::Student);
        $this->createUser('feedback_admin_guard_sa@example.com', UserRole::SuperAdmin);

        $ownerClient = $this->browser();
        $this->submitLogin($ownerClient, $owner->getEmail());
        $feedbackId = $this->createFeedback($ownerClient);
        $detailPath = self::QUEUE.'/'.$feedbackId;
        $transitionPath = $detailPath.'/durum';

        $sa = $this->browser();
        $this->submitLogin($sa, 'feedback_admin_guard_sa@example.com');
        $sa->disableReboot();
        $crawler = $sa->request('GET', $detailPath);
        self::assertResponseIsSuccessful();
        $token = (string) $crawler->filter('[data-testid="admin-feedback-review-form"] input[name="_token"]')->attr('value');
        $valid = ['_token' => $token, 'expected_version' => '0', 'expected_status' => 'new', 'target_status' => 'reviewed'];

        $withoutToken = $valid;
        unset($withoutToken['_token']);
        $sa->request('POST', $transitionPath, $withoutToken);
        self::assertResponseStatusCodeSame(403);
        $sa->request('POST', $transitionPath, array_merge($valid, ['_token' => 'gecersiz']));
        self::assertResponseStatusCodeSame(403);

        foreach ([
            'unknown target' => ['target_status' => 'deleted'],
            'missing target' => ['target_status' => ''],
            'unknown expected' => ['expected_status' => 'bilinmeyen'],
            'same status' => ['target_status' => 'new'],
            'reviewed to new' => ['expected_status' => 'reviewed', 'target_status' => 'new'],
            'missing version' => ['expected_version' => ''],
            'negative version' => ['expected_version' => '-1'],
            'text version' => ['expected_version' => 'abc'],
        ] as $case => $override) {
            $sa->request('POST', $transitionPath, array_merge($valid, $override));
            self::assertResponseStatusCodeSame(422, $case);
            self::assertSelectorExists('[data-testid="admin-feedback-error"]', $case);
            self::assertSelectorTextContains('[data-testid="admin-feedback-status"]', 'Yeni', $case);
        }

        $sa->request('POST', $transitionPath, array_merge($valid, ['expected_version' => '5']));
        self::assertResponseStatusCodeSame(409);
        self::assertSelectorExists('[data-testid="admin-feedback-error"]');
        $sa->request('POST', $transitionPath, array_merge($valid, ['expected_status' => 'reviewed', 'target_status' => 'spam']));
        self::assertResponseStatusCodeSame(409);

        $sa->request('POST', self::QUEUE.'/'.Uuid::v7()->toRfc4122().'/durum', $valid);
        self::assertResponseStatusCodeSame(404);
        $sa->request('GET', self::QUEUE.'/'.Uuid::v7()->toRfc4122());
        self::assertResponseStatusCodeSame(404);

        self::assertSame(['new', null, 0], $this->readState($feedbackId));
        foreach (['feedback_reviewed', 'feedback_marked_spam', 'feedback_spam_restored'] as $action) {
            self::assertCount(0, $this->auditMetadata($action), $action);
        }
    }

    public function testNonSuperAdminRolesCannotReachFeedbackQueue(): void
    {
        $owner = $this->createUser('feedback_admin_role_owner@example.com', UserRole::Student);
        $ownerClient = $this->browser();
        $this->submitLogin($ownerClient, $owner->getEmail());
        $feedbackId = $this->createFeedback($ownerClient);
        $detailPath = self::QUEUE.'/'.$feedbackId;
        $post = ['_token' => 'herhangi', 'expected_version' => '0', 'expected_status' => 'new', 'target_status' => 'spam'];

        $ownerClient->request('GET', self::QUEUE);
        self::assertResponseStatusCodeSame(403);
        $ownerClient->request('GET', $detailPath);
        self::assertResponseStatusCodeSame(403);
        $ownerClient->request('POST', $detailPath.'/durum', $post);
        self::assertResponseStatusCodeSame(403);

        foreach ([
            'feedback_admin_role_admin@example.com' => UserRole::Admin,
            'feedback_admin_role_mod@example.com' => UserRole::Moderator,
            'feedback_admin_role_teacher@example.com' => UserRole::Teacher,
        ] as $email => $role) {
            $this->createUser($email, $role);
            $client = $this->browser();
            $this->submitLogin($client, $email);
            $client->request('GET', self::QUEUE);
            self::assertResponseStatusCodeSame(403, $role->value);
            $client->request('GET', self::QUEUE.'?status=spam');
            self::assertResponseStatusCodeSame(403, $role->value);
            $client->request('GET', $detailPath);
            self::assertResponseStatusCodeSame(403, $role->value);
            $client->request('POST', $detailPath.'/durum', $post);
            self::assertResponseStatusCodeSame(403, $role->value);
        }

        $anon = $this->browser();
        $anon->request('GET', self::QUEUE);
        self::assertResponseRedirects('/giris');
        $anon->request('GET', $detailPath);
        self::assertResponseRedirects('/giris');
        $anon->request('POST', $detailPath.'/durum', $post);
        self::assertResponseRedirects('/giris');

        self::assertSame(['new', null, 0], $this->readState($feedbackId));
    }

    public function testSupportTicketChainStillWorksAndStaysOutOfFeedbackQueue(): void
    {
        $owner = $this->createUser('feedback_admin_ticket_owner@example.com', UserRole::Student);
        $this->createUser('feedback_admin_ticket_sa@example.com', UserRole::SuperAdmin);

        $ownerClient = $this->browser();
        $this->submitLogin($ownerClient, $owner->getEmail());
        $crawler = $ownerClient->request('GET', '/destek/yeni');
        self::assertResponseIsSuccessful();
        $ownerClient->submit($crawler->selectButton('Talebi gönder')->form([
            'subject' => self::TICKET_SUBJECT,
            'body' => self::TICKET_BODY,
        ]));
        self::assertResponseStatusCodeSame(303);
        $location = (string) $ownerClient->getResponse()->headers->get('Location');
        self::assertMatchesRegularExpression('#^/destek/[0-9a-f-]{36}$#', $location);
        $ticketId = substr($location, \strlen('/destek/'));
        $ticketAdminPath = '/yonetim/bolum/destek/'.$ticketId;

        $sa = $this->browser();
        $this->submitLogin($sa, 'feedback_admin_ticket_sa@example.com');
        $sa->disableReboot();

        $sa->request('GET', '/yonetim/bolum/destek');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="admin-support-filters"] a[href="/yonetim/bolum/destek"][aria-current="page"]');
        self::assertCount(1, $this->ticketRowFor($sa->getCrawler(), $ticketId));
        self::assertSame('awaiting', $this->ticketRowFor($sa->getCrawler(), $ticketId)->attr('data-status'));

        foreach (['', '?status=all', '?status=new', '?status=reviewed', '?status=spam'] as $query) {
            $sa->request('GET', self::QUEUE.$query);
            self::assertResponseIsSuccessful();
            self::assertSelectorNotExists('a[href="'.$ticketAdminPath.'"]');
            self::assertStringNotContainsString(self::TICKET_SUBJECT, (string) $sa->getResponse()->getContent());
        }
        $sa->request('GET', self::QUEUE.'/'.$ticketId);
        self::assertResponseStatusCodeSame(404);

        $crawler = $sa->request('GET', $ticketAdminPath);
        self::assertResponseIsSuccessful();
        $token = (string) $crawler->filter('[data-testid="admin-support-reply-form"] input[name="_token"]')->attr('value');
        $sa->request('POST', $ticketAdminPath.'/yanitla', [
            '_token' => $token,
            'expected_version' => '0',
            'expected_status' => 'awaiting',
            'reply_body' => self::TICKET_REPLY,
        ]);
        self::assertResponseRedirects($ticketAdminPath, 303);
        $sa->followRedirect();
        self::assertSelectorTextContains('[data-testid="admin-support-status"]', 'Yanıtlandı');
        self::assertSelectorTextContains('[data-testid="admin-support-reply"]', self::TICKET_REPLY);

        $sa->request('GET', '/yonetim/bolum/destek?status=answered');
        self::assertSame('answered', $this->ticketRowFor($sa->getCrawler(), $ticketId)->attr('data-status'));
        $sa->request('GET', self::QUEUE.'?status=all');
        self::assertStringNotContainsString(self::TICKET_SUBJECT, (string) $sa->getResponse()->getContent());

        self::assertSame(0, $this->ownerFeedbackCount('feedback_admin_ticket_owner@example.com'));
        self::assertCount(0, $this->auditMetadata('feedback_created'));
        self::assertCount(1, $this->auditMetadata('support_ticket_replied'));

        $ownerClient = $this->browser();
        $this->submitLogin($ownerClient, $owner->getEmail());
        $ownerClient->request('GET', '/destek/'.$ticketId);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-testid="support-status"]', 'Yanıtlandı');
        $ownerClient->request('GET', '/geri-bildirim');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="feedback-empty"]');
    }

    /**
     * @param array{new: int, reviewed: int, spam: int, all: int} $expected
     */
    private function assertListed(KernelBrowser $sa, array $expected, string $feedbackId): void
    {
        foreach ($expected as $filter => $count) {
            $sa->request('GET', self::QUEUE.'?status='.$filter);
            self::assertResponseIsSuccessful();
            self::assertCount($count, $this->rowFor($sa->getCrawler(), $feedbackId), 'filter '.$filter);
        }
        $sa->request('GET', self::QUEUE);
        self::assertResponseIsSuccessful();
        self::assertCount($expected['new'], $this->rowFor($sa->getCrawler(), $feedbackId), 'default filter');
    }

    private function assertFormState(Crawler $crawler, string $testId, string $version, string $expected, string $target): void
    {
        $form = $crawler->filter('[data-testid="'.$testId.'"]');
        self::assertCount(1, $form, $testId);
        self::assertSame($version, $form->filter('input[name="expected_version"]')->attr('value'));
        self::assertSame($expected, $form->filter('input[name="expected_status"]')->attr('value'));
        self::assertSame($target, $form->filter('input[name="target_status"]')->attr('value'));
    }

    private function rowFor(Crawler $crawler, string $feedbackId): Crawler
    {
        return $crawler->filter('[data-testid="admin-feedback-row"]')->reduce(
            static fn (Crawler $row): bool => 1 === $row->filter('a[href="'.self::QUEUE.'/'.$feedbackId.'"]')->count(),
        );
    }

    private function ticketRowFor(Crawler $crawler, string $ticketId): Crawler
    {
        return $crawler->filter('[data-testid="admin-support-row"]')->reduce(
            static fn (Crawler $row): bool => 1 === $row->filter('a[href="/yonetim/bolum/destek/'.$ticketId.'"]')->count(),
        );
    }

    private function createFeedback(KernelBrowser $ownerClient): string
    {
        $crawler = $ownerClient->request('GET', '/geri-bildirim/yeni');
        self::assertResponseIsSuccessful();
        $ownerClient->submit($crawler->selectButton('Geri bildirimi gönder')->form([
            'type' => 'suggestion',
            'subject' => self::SUBJECT,
            'body' => self::BODY,
        ]));
        self::assertResponseStatusCodeSame(303);
        $location = (string) $ownerClient->getResponse()->headers->get('Location');
        self::assertMatchesRegularExpression('#^/geri-bildirim/[0-9a-f-]{36}$#', $location);

        return substr($location, \strlen('/geri-bildirim/'));
    }

    /**
     * Isolated DB read — never touch an active KernelBrowser container (createClient/shutdown races).
     *
     * @return array{0: string, 1: string|null, 2: int}
     */
    private function readState(string $feedbackId): array
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $row = $em->getConnection()->fetchAssociative(
            'SELECT status, status_before_spam, version FROM feedback_submissions WHERE id = ?',
            [Uuid::fromString($feedbackId)->toBinary()],
        );
        self::ensureKernelShutdown();
        self::assertIsArray($row);
        $before = $row['status_before_spam'];

        return [(string) $row['status'], null === $before ? null : (string) $before, (int) $row['version']];
    }

    private function ownerFeedbackCount(string $email): int
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $count = (int) $em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM feedback_submissions f INNER JOIN users u ON u.id = f.owner_id WHERE u.normalized_email = ?',
            [$email],
        );
        self::ensureKernelShutdown();

        return $count;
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
        $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', 'Ad', 'Geri', $initial);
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
                $conn->executeStatement("DELETE FROM user_notifications WHERE recipient_id IN (SELECT id FROM users WHERE normalized_email LIKE 'feedback_admin_%@example.com')");
            }
            if ($schema->tablesExist(['feedback_submissions'])) {
                $conn->executeStatement("DELETE FROM feedback_submissions WHERE owner_id IN (SELECT id FROM users WHERE normalized_email LIKE 'feedback_admin_%@example.com')");
            }
            if ($schema->tablesExist(['support_tickets'])) {
                $conn->executeStatement("DELETE FROM support_tickets WHERE owner_id IN (SELECT id FROM users WHERE normalized_email LIKE 'feedback_admin_%@example.com')");
            }
            if ($schema->tablesExist(['security_audit_events'])) {
                $conn->executeStatement("DELETE FROM security_audit_events WHERE action IN ('feedback_created', 'feedback_reviewed', 'feedback_marked_spam', 'feedback_spam_restored', 'support_ticket_created', 'support_ticket_replied')");
            }
            if ($schema->tablesExist(['users'])) {
                $conn->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'feedback_admin_%@example.com'");
            }
            if ($conn->isConnected()) {
                $conn->close();
            }
            self::ensureKernelShutdown();
        } catch (\Throwable) {
        }
    }
}
