<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Entity\User;
use App\Enum\AccessPackageTargetType;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\UserRepository;
use App\Service\AccessPackageManager;
use App\Service\Admin\AdminCommerceCatalogQuery;
use App\Service\CommerceOrderManager;
use App\Service\UserFactory;
use App\Tests\Support\AccessEntitlementDbCleanup;
use App\Tests\Support\CommerceDbCleanup;
use App\Tests\Support\CommerceScenario;
use Doctrine\DBAL\Logging\Middleware as LoggingMiddleware;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\AbstractLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Uid\Uuid;

final class AdminCommerceCatalogHttpTest extends WebTestCase
{
    private const PASSWORD = 'Guclu-Parola-123!';

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        try {
            if (static::$booted) {
                $this->purgeCommerceRows();
            }
        } catch (\Throwable) {
            self::ensureKernelShutdown();
        }
        parent::tearDown();
    }

    public function testAnonymousRedirectsOnAllCommerceLists(): void
    {
        $client = static::createClient();
        foreach (['/yonetim/paketler', '/yonetim/teklifler', '/yonetim/siparisler', '/yonetim/abonelikler', '/yonetim/lisanslar'] as $path) {
            $client->request('GET', $path);
            self::assertResponseRedirects('/giris');
        }
    }

    public function testTeacherStudentParentModeratorForbidden(): void
    {
        $client = static::createClient();
        foreach ([UserRole::Teacher, UserRole::Student, UserRole::Parent, UserRole::Moderator] as $role) {
            $email = 'cmr_deny_'.strtolower($role->name).'_'.bin2hex(random_bytes(3)).'@example.com';
            $this->loginAs($client, $email, $role);
            $client->request('GET', '/yonetim/paketler');
            self::assertResponseStatusCodeSame(403, \sprintf('%s paketler', $role->value));
            $client->restart();
        }
    }

    public function testAdminAndSuperAdminSeeEmptyListsAfterPurge(): void
    {
        Clock::set(new MockClock('2026-09-13 12:00:00'));
        self::bootKernel();
        $this->purgeCommerceRows();
        self::ensureKernelShutdown();

        foreach ([UserRole::Admin, UserRole::SuperAdmin] as $role) {
            $client = static::createClient();
            $this->loginAs($client, 'cmr_empty_'.strtolower($role->name).'_'.bin2hex(random_bytes(3)).'@example.com', $role);
            foreach ([
                '/yonetim/paketler' => 'Paket yok',
                '/yonetim/teklifler' => 'Teklif yok',
                '/yonetim/siparisler' => 'Sipariş yok',
                '/yonetim/abonelikler' => 'Abonelik yok',
                '/yonetim/lisanslar' => 'Lisans yok',
            ] as $path => $emptyCopy) {
                $client->request('GET', $path);
                self::assertResponseIsSuccessful(\sprintf('%s %s', $role->value, $path));
                self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
                self::assertSelectorTextContains('body', $emptyCopy);
            }
            self::ensureKernelShutdown();
        }
    }

    public function testPackageOfferOrderFixtureListDetailAndMoneyFormat(): void
    {
        Clock::set(new MockClock('2026-09-13 12:00:00'));
        self::bootKernel();
        $this->purgeCommerceRows();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $scenario = new CommerceScenario(static::getContainer(), $em);
        $sa = $scenario->superAdmin('cmr_fx_actor_'.bin2hex(random_bytes(3)).'@example.com');
        $suffix = 'cmrfx'.bin2hex(random_bytes(2));
        $version = $scenario->activeVersion($sa, $suffix);
        $offer = $scenario->activeOffer($sa, $version, $suffix.'_offer', 12345, 0);
        $buyerEmail = 'cmr_fx_buyer_'.bin2hex(random_bytes(3)).'@example.com';
        $buyer = $scenario->activeUser($buyerEmail);
        $order = $scenario->service(CommerceOrderManager::class)->createUserOrder(
            $buyer,
            $buyer,
            [['offer' => $offer, 'quantity' => 1]],
            'create_order',
        );
        $packageId = $version->getPackage()->getId()->toRfc4122();
        $offerId = $offer->getId()->toRfc4122();
        $orderId = $order->getId()->toRfc4122();
        $orderRef = $order->getPublicReference();
        $packageCode = $suffix.'_pkg';
        self::ensureKernelShutdown();

        $client = static::createClient();
        $this->loginAs($client, 'cmr_fx_admin_'.bin2hex(random_bytes(3)).'@example.com', UserRole::Admin);

        $client->request('GET', '/yonetim/paketler');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', $packageCode);

        $client->request('GET', '/yonetim/paketler/'.$packageId);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Sürüm geçmişi');
        self::assertSelectorTextContains('body', 'Sürüm 1');
        self::assertSelectorTextContains('body', $suffix.'_offer');

        $client->request('GET', '/yonetim/teklifler');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', $suffix.'_offer');
        self::assertSelectorTextContains('body', '₺123,45');

        $client->request('GET', '/yonetim/teklifler/'.$offerId);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', '₺123,45');

        $client->request('GET', '/yonetim/siparisler');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', $orderRef);

        $client->request('GET', '/yonetim/siparisler/'.$orderId);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', $orderRef);
        self::assertSelectorTextContains('body', 'Kalemler');
        self::assertStringNotContainsString($buyerEmail, (string) $client->getResponse()->getContent());

        $client->request('GET', '/yonetim/paketler/'.Uuid::v7()->toRfc4122());
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/yonetim/teklifler?status=not_a_status');
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/yonetim/siparisler?status=not_a_status');
        self::assertResponseStatusCodeSame(404);
    }

    public function testAdminSeesCommerceNavWithoutPaymentOps(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'cmr_nav_admin_'.bin2hex(random_bytes(3)).'@example.com', UserRole::Admin);
        $client->request('GET', '/yonetim/paketler');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#nav-group-sales');
        self::assertSelectorExists('#panel-sidebar a[href="/yonetim/paketler"][aria-current="page"]');
        self::assertSelectorExists('#panel-sidebar a[href="/yonetim/teklifler"]');
        self::assertSelectorExists('#panel-sidebar a[href="/yonetim/siparisler"]');
        self::assertSelectorExists('#panel-sidebar a[href="/yonetim/abonelikler"]');
        self::assertSelectorExists('#panel-sidebar a[href="/yonetim/lisanslar"]');
        self::assertSelectorNotExists('#panel-sidebar a[href="/yonetim/odemeler"]');
        self::assertSelectorNotExists('#panel-sidebar a[href="/yonetim/webhook"]');
        self::assertSelectorNotExists('#panel-sidebar a[href="/yonetim/uzlastirma"]');
    }

    public function testSuperAdminSalesAndFinanceGroupsSplitInOrder(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'cmr_nav_sa_'.bin2hex(random_bytes(3)).'@example.com', UserRole::SuperAdmin);
        $client->request('GET', '/yonetim');
        self::assertResponseIsSuccessful();
        $salesHrefs = $client->getCrawler()->filter('#nav-group-sales a.panel-nav-link')->extract(['href']);
        self::assertSame([
            '/yonetim/paketler',
            '/yonetim/teklifler',
            '/yonetim/siparisler',
            '/yonetim/abonelikler',
            '/yonetim/lisanslar',
            '/yonetim/deneme-uyeligi',
        ], $salesHrefs);
        $financeHrefs = $client->getCrawler()->filter('#nav-group-finance a.panel-nav-link')->extract(['href']);
        self::assertSame([
            '/yonetim/odemeler',
            '/yonetim/webhook',
            '/yonetim/uzlastirma',
        ], $financeHrefs);
    }

    public function testDraftPackageAppearsForSuperAdminList(): void
    {
        Clock::set(new MockClock('2026-09-13 12:00:00'));
        self::bootKernel();
        $this->purgeCommerceRows();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $scenario = new CommerceScenario(static::getContainer(), $em);
        $email = 'cmr_draft_sa_'.bin2hex(random_bytes(3)).'@example.com';
        $sa = $scenario->superAdmin($email);
        $code = 'cmr_draft_'.bin2hex(random_bytes(2));
        $package = $scenario->service(AccessPackageManager::class)->create(
            $sa,
            $code,
            'Commerce Draft Paket',
            null,
            AccessPackageTargetType::Individual,
            30,
            null,
            'create_cmr_draft',
        );
        self::ensureKernelShutdown();

        $client = static::createClient();
        $this->submitLogin($client, $email);
        $client->request('GET', '/yonetim/paketler');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', $code);
        $client->request('GET', '/yonetim/paketler/'.$package->getId()->toRfc4122());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Commerce Draft Paket');
    }

    public function testPackageAndOfferListQueriesStayBoundedWithThirtyRows(): void
    {
        Clock::set(new MockClock('2026-09-13 12:00:00'));
        self::bootKernel();
        $this->purgeCommerceRows();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $scenario = new CommerceScenario(static::getContainer(), $em);
        $sa = $scenario->superAdmin('cmr_bound_sa_'.bin2hex(random_bytes(3)).'@example.com');
        $packages = $scenario->service(AccessPackageManager::class);
        $shared = $scenario->activeVersion($sa, 'bndshare'.bin2hex(random_bytes(2)));
        for ($i = 0; $i < 30; ++$i) {
            $scenario->activeOffer($sa, $shared, \sprintf('bnd_offer_%02d_%s', $i, bin2hex(random_bytes(1))), 1000 + $i, 0);
            $packages->create(
                $sa,
                \sprintf('bnd_pkg_%02d_%s', $i, bin2hex(random_bytes(1))),
                \sprintf('Bound Paket %02d', $i),
                null,
                AccessPackageTargetType::Individual,
                30,
                null,
                'create_bound_draft',
            );
        }

        $counter = new class extends AbstractLogger {
            public int $count = 0;

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                ++$this->count;
            }
        };
        $connection = $em->getConnection();
        $configuration = $connection->getConfiguration();
        $configuration->setMiddlewares(array_merge(
            [new LoggingMiddleware($counter)],
            $configuration->getMiddlewares(),
        ));
        $connection->close();

        /** @var AdminCommerceCatalogQuery $query */
        $query = static::getContainer()->get(AdminCommerceCatalogQuery::class);
        $actorId = $sa->getId();

        $before = $counter->count;
        $packagePage = $query->listPackages($actorId, ['page' => 1, 'page_size' => 100]);
        $packageQueries = $counter->count - $before;
        self::assertGreaterThanOrEqual(30, $packagePage->totalCount);
        self::assertLessThanOrEqual(10, $packageQueries, \sprintf('listPackages used %d queries', $packageQueries));

        $before = $counter->count;
        $offerPage = $query->listOffers($actorId, ['page' => 1, 'page_size' => 100]);
        $offerQueries = $counter->count - $before;
        self::assertGreaterThanOrEqual(30, $offerPage->totalCount);
        self::assertLessThanOrEqual(10, $offerQueries, \sprintf('listOffers used %d queries', $offerQueries));

        // Growth check: one more package must not raise listPackages query count.
        $packages->create(
            $sa,
            'bnd_extra_'.bin2hex(random_bytes(2)),
            'Extra Bound',
            null,
            AccessPackageTargetType::Individual,
            30,
            null,
            'create_bound_extra',
        );
        $before = $counter->count;
        $query->listPackages($actorId, ['page' => 1, 'page_size' => 100]);
        $afterExtra = $counter->count - $before;
        self::assertSame($packageQueries, $afterExtra);
    }

    private function purgeCommerceRows(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $connection = $em->getConnection();
        CommerceDbCleanup::deleteAll($connection);
        AccessEntitlementDbCleanup::deleteAll($connection);
        $connection->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'cmr_%@example.com'");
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
