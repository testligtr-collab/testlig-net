<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Entity\AccessPackage;
use App\Entity\User;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\AccessPackageRepository;
use App\Repository\UserRepository;
use App\Service\CommerceOrderManager;
use App\Service\UserFactory;
use App\Tests\Support\AccessEntitlementDbCleanup;
use App\Tests\Support\CommerceDbCleanup;
use App\Tests\Support\CommerceScenario;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

final class AdminPackageManagementHttpTest extends WebTestCase
{
    private const PASSWORD = 'Guclu-Parola-123!';

    protected function tearDown(): void
    {
        try {
            if (static::$booted) {
                $this->purgeCommerceRows();
            }
        } catch (\Throwable) {
            self::ensureKernelShutdown();
        }
        parent::tearDown();
    }

    public function testPermissionMatrixAndAdminCannotWrite(): void
    {
        $client = static::createClient();
        foreach ([UserRole::Teacher, UserRole::Moderator] as $role) {
            $this->loginAs($client, 'pkg_deny_'.strtolower($role->name).'_'.bin2hex(random_bytes(3)).'@example.com', $role);
            $client->request('GET', '/yonetim/paketler/yeni');
            self::assertResponseStatusCodeSame(403, $role->value);
            $client->restart();
        }

        $this->loginAs($client, 'pkg_admin_'.bin2hex(random_bytes(3)).'@example.com', UserRole::Admin);
        $client->request('GET', '/yonetim/paketler');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('a[href="/yonetim/paketler/yeni"]');
        $client->request('GET', '/yonetim/paketler/yeni');
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/yonetim/paketler/yeni', [
            'code' => 'admin_pkg',
            'name' => 'Admin paket',
            'target_type' => 'individual',
            '_token' => 'x',
        ]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testSuperAdminCreatesEditsAndAuditRecordsChangedFields(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'pkg_sa_'.bin2hex(random_bytes(3)).'@example.com', UserRole::SuperAdmin);

        $client->request('GET', '/yonetim/paketler');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[href="/yonetim/paketler/yeni"]');

        $crawler = $client->request('GET', '/yonetim/paketler/yeni');
        self::assertResponseIsSuccessful();
        $code = 'ui_pkg_'.bin2hex(random_bytes(3));
        $client->submit($crawler->selectButton('Taslağı kaydet')->form([
            'code' => $code,
            'name' => 'Deneme paketi',
            'description' => 'Kısa açıklama',
            'target_type' => 'individual',
            'default_validity_days' => '30',
            'default_seat_limit' => '',
        ]));
        self::assertResponseRedirects();
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Deneme paketi');
        self::assertSelectorExists('a[href$="/duzenle"]');

        $detailUrl = (string) $client->getRequest()->getUri();
        $packageId = basename(parse_url($detailUrl, \PHP_URL_PATH) ?: '');
        self::assertTrue(Uuid::isValid($packageId));

        $edit = $client->request('GET', '/yonetim/paketler/'.$packageId.'/duzenle');
        self::assertResponseIsSuccessful();
        $client->submit($edit->selectButton('Kaydet')->form([
            'name' => 'Güncel paket',
            'description' => 'Kısa açıklama',
            'default_validity_days' => '30',
            'default_seat_limit' => '',
        ]));
        self::assertResponseRedirects('/yonetim/paketler/'.$packageId);

        self::ensureKernelShutdown();
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $row = $em->getConnection()->fetchAssociative(
            "SELECT metadata FROM security_audit_events WHERE action = 'access_package_updated' AND JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.package_id')) = ? ORDER BY occurred_at DESC LIMIT 1",
            [$packageId],
        );
        self::assertIsArray($row);
        $metadata = json_decode((string) $row['metadata'], true, 8, \JSON_THROW_ON_ERROR);
        self::assertIsArray($metadata);
        self::assertContains('name', $metadata['changed_fields']);
        self::assertNotContains('default_validity_days', $metadata['changed_fields']);
    }

    public function testMissingCsrfIsRejected(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'pkg_csrf_'.bin2hex(random_bytes(3)).'@example.com', UserRole::SuperAdmin);
        $client->request('POST', '/yonetim/paketler/yeni', [
            'code' => 'csrf_pkg_'.bin2hex(random_bytes(2)),
            'name' => 'CSRF paket',
            'target_type' => 'individual',
        ]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testSoldPackageCannotBeDeletedAndUnsoldDraftCan(): void
    {
        self::bootKernel();
        $this->purgeCommerceRows();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $scenario = new CommerceScenario(static::getContainer(), $em);
        $saEmail = 'pkg_del_sa_'.bin2hex(random_bytes(3)).'@example.com';
        $sa = $scenario->superAdmin($saEmail);
        $suffix = 'pkgdel'.bin2hex(random_bytes(2));
        $version = $scenario->activeVersion($sa, $suffix);
        $offer = $scenario->activeOffer($sa, $version, $suffix.'_offer', 15000, 0);
        $buyer = $scenario->activeUser('pkg_del_buyer_'.bin2hex(random_bytes(3)).'@example.com');
        $scenario->service(CommerceOrderManager::class)->createUserOrder(
            $buyer,
            $buyer,
            [['offer' => $offer, 'quantity' => 1]],
            'create_order',
        );
        $soldId = $version->getPackage()->getId()->toRfc4122();
        $draft = $scenario->service(\App\Service\AccessPackageManager::class)->create(
            $sa,
            $suffix.'_draft',
            'Silinecek taslak',
            null,
            \App\Enum\AccessPackageTargetType::Individual,
            30,
            null,
            'create_draft',
        );
        $draftId = $draft->getId()->toRfc4122();
        self::ensureKernelShutdown();

        $client = static::createClient();
        $this->submitLogin($client, $saEmail);

        $confirm = $client->request('GET', '/yonetim/paketler/'.$soldId.'/sil');
        self::assertResponseIsSuccessful();
        $client->submit($confirm->selectButton('Paketi sil')->form(['confirm' => '1']));
        self::assertResponseRedirects('/yonetim/paketler/'.$soldId);
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'silinemez');

        self::ensureKernelShutdown();
        self::bootKernel();
        $packages = static::getContainer()->get(AccessPackageRepository::class);
        self::assertInstanceOf(AccessPackageRepository::class, $packages);
        self::assertInstanceOf(AccessPackage::class, $packages->findOneById(Uuid::fromString($soldId)));
        self::ensureKernelShutdown();

        $client = static::createClient();
        $this->submitLogin($client, $saEmail);
        $draftConfirm = $client->request('GET', '/yonetim/paketler/'.$draftId.'/sil');
        self::assertResponseIsSuccessful();
        $client->submit($draftConfirm->selectButton('Paketi sil')->form(['confirm' => '1']));
        self::assertResponseRedirects('/yonetim/paketler');

        self::ensureKernelShutdown();
        self::bootKernel();
        $packages = static::getContainer()->get(AccessPackageRepository::class);
        self::assertInstanceOf(AccessPackageRepository::class, $packages);
        self::assertNull($packages->findOneById(Uuid::fromString($draftId)));
        self::assertInstanceOf(AccessPackage::class, $packages->findOneById(Uuid::fromString($soldId)));
    }

    private function purgeCommerceRows(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $connection = $em->getConnection();
        CommerceDbCleanup::deleteAll($connection);
        AccessEntitlementDbCleanup::deleteAll($connection);
        $connection->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'pkg_%@example.com'");
    }

    private function loginAs(KernelBrowser $client, string $email, UserRole $role): User
    {
        $user = $this->createPrivilegedUser($email, $role);
        $this->submitLogin($client, $email);

        return $user;
    }

    private function createPrivilegedUser(string $email, UserRole $role): User
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var UserFactory $factory */
        $factory = static::getContainer()->get(UserFactory::class);
        $initial = $role->isPrivilegedBootstrapRole() ? UserRole::Teacher : $role;
        $user = $factory->createAndPersist($email, self::PASSWORD, 'Ad', 'Min', $initial);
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
        self::assertResponseIsSuccessful();
        $client->submit($crawler->selectButton('Giriş yap')->form([
            '_username' => $email,
            '_password' => self::PASSWORD,
        ]));
        $client->followRedirect();
    }
}
