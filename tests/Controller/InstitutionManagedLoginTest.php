<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Enum\UserAccountOrigin;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Exception\DuplicateUsernameException;
use App\Repository\UserRepository;
use App\Service\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Görev 82 PR A: username login for institution-managed student accounts.
 */
final class InstitutionManagedLoginTest extends WebTestCase
{
    private const PASSWORD = 'kedi-47-masa';

    public function testManagedStudentSignsInWithUsernameInAnyCase(): void
    {
        $user = $this->createManaged('g82test.ayse.101');
        self::assertTrue($user->isInstitutionManaged());
        self::assertSame(UserAccountOrigin::InstitutionManaged, $user->getAccountOrigin());
        self::assertSame(UserStatus::Active, $user->getStatus());
        self::assertFalse($user->hasDeliverableEmail());

        $client = static::createClient();
        $this->login($client, 'G82TEST.Ayşe.101', self::PASSWORD);
        self::assertResponseRedirects('/ogrenci/kurulum');
    }

    public function testWrongPasswordAndUnknownUsernameFail(): void
    {
        $this->createManaged('g82test.wrong.1');

        $client = static::createClient();
        $this->login($client, 'g82test.wrong.1', 'yanlis-parola');
        self::assertResponseRedirects('/giris');
        $client->followRedirect();
        self::assertSelectorExists('.auth-alert');

        $client = $this->newClient();
        $this->login($client, 'g82test.hic.yok', self::PASSWORD);
        self::assertResponseRedirects('/giris');
    }

    public function testEmailLoginStillWorksAndSelfServiceHasNoUsernameLogin(): void
    {
        self::bootKernel();
        $factory = static::getContainer()->get(UserFactory::class);
        self::assertInstanceOf(UserFactory::class, $factory);
        $user = $factory->createAndPersist('g82test-self@example.com', self::PASSWORD, 'Ad', 'Soyad', UserRole::Parent);
        $user->markEmailVerified();
        $user->transitionTo(UserStatus::Active);
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        $users->save($user);
        self::assertNull($user->getUsername());
        self::assertFalse($user->isInstitutionManaged());
        self::assertTrue($user->hasDeliverableEmail());
        self::ensureKernelShutdown();

        $client = static::createClient();
        $this->login($client, 'g82test-self', self::PASSWORD);
        self::assertResponseRedirects('/giris');

        $client = $this->newClient();
        $this->login($client, 'g82test-self@example.com', self::PASSWORD);
        self::assertResponseRedirects('/veli');
    }

    public function testAnyAccountSignsInWithItsMemberCode(): void
    {
        self::bootKernel();
        $factory = static::getContainer()->get(UserFactory::class);
        self::assertInstanceOf(UserFactory::class, $factory);
        $user = $factory->createAndPersist('g82test-code@example.com', self::PASSWORD, 'Ad', 'Soyad', UserRole::Parent);
        $user->markEmailVerified();
        $user->transitionTo(UserStatus::Active);
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        $users->save($user);
        self::assertNull($user->getMemberCode());
        self::ensureKernelShutdown();

        // The member code is given on the first account page visit and shown there.
        $client = static::createClient();
        $this->login($client, 'g82test-code@example.com', self::PASSWORD);
        $client->request('GET', '/hesabim');
        self::assertResponseIsSuccessful();
        $shown = trim($client->getCrawler()->filter('[data-testid="account-member-code"] strong')->text());
        self::assertMatchesRegularExpression('/^TL-\d{7}$/', $shown);
        $client->request('GET', '/hesabim');
        self::assertSame($shown, trim($client->getCrawler()->filter('[data-testid="account-member-code"] strong')->text()), 'The code never changes.');

        $client = $this->newClient();
        $this->login($client, strtolower(str_replace('-', ' ', $shown)), self::PASSWORD);
        self::assertResponseRedirects('/veli');

        $client = $this->newClient();
        $this->login($client, $shown, 'yanlis-parola');
        self::assertResponseRedirects('/giris');

        $client = $this->newClient();
        $this->login($client, 'TL-0000000' === $shown ? 'TL-0000001' : 'TL-0000000', self::PASSWORD);
        self::assertResponseRedirects('/giris');
    }

    public function testUsernameMustBeUnique(): void
    {
        $this->createManaged('g82test.tekil');

        self::bootKernel();
        $factory = static::getContainer()->get(UserFactory::class);
        self::assertInstanceOf(UserFactory::class, $factory);

        $this->expectException(DuplicateUsernameException::class);
        $factory->createInstitutionManagedStudent('G82TEST.Tekil', self::PASSWORD, 'Ad', 'Soyad');
    }

    public function testPasswordResetEmailIsNeverSentToManagedAccounts(): void
    {
        $user = $this->createManaged('g82test.reset');

        $client = static::createClient();
        $crawler = $client->request('GET', '/sifremi-unuttum');
        $client->submit($crawler->selectButton('Bağlantı gönder')->form([
            'forgot_password_form[email]' => $user->getEmail(),
        ]));
        self::assertResponseRedirects('/sifremi-unuttum/eposta-kontrol');
        self::assertEmailCount(0);
    }

    public function testAccountPageShowsUsernameInsteadOfPlaceholderEmail(): void
    {
        $this->createManaged('g82test.hesap');
        $client = static::createClient();
        $this->login($client, 'g82test.hesap', self::PASSWORD);
        $client->request('GET', '/hesabim');
        if ($client->getResponse()->isRedirect()) {
            $client->followRedirect();
        }
        $html = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString(User::MANAGED_EMAIL_DOMAIN, $html);
    }

    private function createManaged(string $username): User
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $factory = static::getContainer()->get(UserFactory::class);
        self::assertInstanceOf(UserFactory::class, $factory);
        $user = $factory->createInstitutionManagedStudent($username, self::PASSWORD, 'Ayşe', 'Yılmaz');
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        $users->save($user);
        self::ensureKernelShutdown();

        return $user;
    }

    private function login(KernelBrowser $client, string $identifier, string $password): void
    {
        $crawler = $client->request('GET', '/giris');
        $client->submit($crawler->selectButton('Giriş yap')->form([
            '_username' => $identifier,
            '_password' => $password,
        ]));
    }

    private function newClient(): KernelBrowser
    {
        self::ensureKernelShutdown();

        return static::createClient();
    }

    protected function tearDown(): void
    {
        try {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $conn = $em->getConnection();
            $conn->executeStatement("DELETE FROM reset_password_request WHERE user_id IN (SELECT id FROM users WHERE normalized_email LIKE 'g82test%')");
            $conn->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'g82test%'");
        } catch (\Throwable) {
        }
        parent::tearDown();
    }
}
