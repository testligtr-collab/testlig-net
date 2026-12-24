<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\UserRepository;
use App\Service\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * M33 KVKK: self-service download, erasure request, Super Admin anonymize or reject.
 */
final class PrivacyRequestFlowTest extends WebTestCase
{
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

    public function testDownloadRequestAnonymizeAndReject(): void
    {
        $this->createUser('privacy_sa@example.com', UserRole::SuperAdmin);
        $this->createUser('privacy_admin@example.com', UserRole::Admin);
        $this->createUser('privacy_student@example.com', UserRole::Student, 'Zeynep', 'Kara');
        $this->createUser('privacy_other@example.com', UserRole::Student, 'Mert', 'Ak');

        $student = $this->browser();
        $this->submitLogin($student, 'privacy_student@example.com');
        $student->request('GET', '/hesabim');
        self::assertSelectorExists('[data-testid="account-privacy-link"]');
        $crawler = $student->request('GET', '/hesabim/kisisel-verilerim');
        self::assertResponseIsSuccessful();

        $student->request('POST', '/hesabim/kisisel-verilerim/indir', ['_token' => 'bad']);
        self::assertResponseStatusCodeSame(403);
        $crawler = $student->request('GET', '/hesabim/kisisel-verilerim');
        $student->submit($crawler->filter('form')->reduce(static fn ($f): bool => str_contains((string) $f->attr('action'), '/indir'))->form());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('attachment', (string) $student->getResponse()->headers->get('Content-Disposition'));
        $json = json_decode((string) $student->getResponse()->getContent(), true);
        self::assertIsArray($json);
        self::assertSame('Zeynep', $json['hesap']['ad'] ?? null);
        self::assertSame('privacy_student@example.com', $json['hesap']['e_posta'] ?? null);
        $raw = (string) $student->getResponse()->getContent();
        self::assertStringNotContainsString('privacy_other@example.com', $raw);
        self::assertStringNotContainsString('$2y$', $raw);
        self::assertStringNotContainsString('argon', $raw);

        $crawler = $student->request('GET', '/hesabim/kisisel-verilerim');
        $form = $crawler->filter('form')->reduce(static fn ($f): bool => str_contains((string) $f->attr('action'), '/silme-talebi'))->form();
        $student->submit($form, ['note' => 'Artik kullanmiyorum', 'confirm' => '1']);
        self::assertResponseRedirects('/hesabim/kisisel-verilerim');
        $student->followRedirect();
        self::assertSelectorExists('[data-testid="privacy-erasure-open"]');
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM privacy_requests WHERE status = 'open'"));

        $admin = $this->browser();
        $this->submitLogin($admin, 'privacy_admin@example.com');
        $admin->request('GET', '/yonetim/bolum/kvkk-talepleri');
        self::assertResponseStatusCodeSame(403);

        $sa = $this->browser();
        $this->submitLogin($sa, 'privacy_sa@example.com');
        $crawler = $sa->request('GET', '/yonetim/bolum/kvkk-talepleri');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="privacy-requests"]', 'Zeynep Kara');
        self::assertSelectorTextContains('[data-testid="privacy-requests"]', 'Artik kullanmiyorum');
        $anonymize = $crawler->filter('[data-testid="privacy-requests"] form')->first()->form();
        $sa->submit($anonymize);
        self::assertResponseRedirects();
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM privacy_requests WHERE status = 'open'"), 'Without confirmation nothing happens.');
        $crawler = $sa->request('GET', '/yonetim/bolum/kvkk-talepleri');
        $sa->submit($crawler->filter('[data-testid="privacy-requests"] form')->first()->form(), ['confirm' => '1']);
        self::assertResponseRedirects();

        self::assertSame(0, $this->scalar("SELECT COUNT(*) FROM users WHERE normalized_email = 'privacy_student@example.com'"));
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM users WHERE first_name = 'Silinmiş' AND status = 'archived' AND normalized_email LIKE 'silindi-%@silinmis.testlig.invalid'"));
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM privacy_requests WHERE status = 'completed' AND note IS NULL"));
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM security_audit_events WHERE action = 'privacy_request_completed'"));

        $gone = $this->browser();
        $crawler = $gone->request('GET', '/giris');
        $gone->submit($crawler->selectButton('Giriş yap')->form(['_username' => 'privacy_student@example.com', '_password' => 'Guclu-Parola-123!']));
        $gone->request('GET', '/hesabim');
        self::assertResponseRedirects();

        // A second student's request is rejected with a reason.
        $other = $this->browser();
        $this->submitLogin($other, 'privacy_other@example.com');
        $crawler = $other->request('GET', '/hesabim/kisisel-verilerim');
        $other->submit($crawler->filter('form')->reduce(static fn ($f): bool => str_contains((string) $f->attr('action'), '/silme-talebi'))->form(), ['confirm' => '1']);
        $sa = $this->browser();
        $this->submitLogin($sa, 'privacy_sa@example.com');
        $crawler = $sa->request('GET', '/yonetim/bolum/kvkk-talepleri');
        $reject = $crawler->filter('[data-testid="privacy-requests"] form')->reduce(static fn ($f): bool => str_contains((string) $f->attr('action'), '/reddet'))->first()->form();
        $sa->submit($reject, ['reason' => 'Acik odevi var, once teslim etmeli']);
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM privacy_requests WHERE status = 'rejected'"));
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM users WHERE normalized_email = 'privacy_other@example.com' AND status = 'active'"));
    }

    private function scalar(string $sql): int
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $value = (int) $em->getConnection()->fetchOne($sql);
        self::ensureKernelShutdown();

        return $value;
    }

    private function browser(): KernelBrowser
    {
        self::ensureKernelShutdown();

        return static::createClient();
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

    private function createUser(string $email, UserRole $role, string $first = 'Ad', string $last = 'Soyad'): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var UserFactory $factory */
        $factory = static::getContainer()->get(UserFactory::class);
        $initial = $role->isPrivilegedBootstrapRole() ? UserRole::Teacher : $role;
        $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', $first, $last, $initial);
        $user->markEmailVerified(new \DateTimeImmutable('2026-01-01 00:00:00'));
        $user->transitionTo(UserStatus::Active);
        if ($initial !== $role) {
            $user->addGlobalRole($role);
        }
        /** @var UserRepository $users */
        $users = static::getContainer()->get(UserRepository::class);
        $users->save($user);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        if (UserRole::Student !== $role) {
            \App\Tests\Support\SchoolListFixtures::completeTeacher($em, $user);
        }
        self::ensureKernelShutdown();
    }

    private function cleanup(): void
    {
        try {
            self::ensureKernelShutdown();
            self::bootKernel();
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $conn = $em->getConnection();
            $conn->executeStatement('DELETE FROM privacy_requests');
            $conn->executeStatement("DELETE FROM security_audit_events WHERE action LIKE 'privacy\\_%'");
            $conn->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'privacy\\_%@example.com' OR normalized_email LIKE 'silindi-%@silinmis.testlig.invalid'");
            self::ensureKernelShutdown();
        } catch (\Throwable) {
        }
    }
}
