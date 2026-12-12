<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\User;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\UserRepository;
use App\Service\UserFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Documented Admin vs SuperAdmin matrix for commerce + SA-only ops.
 *
 * Product mismatches are asserted as current behavior (not changed in this slice).
 */
final class AdminSuperAdminMatrixTest extends WebTestCase
{
    private const PASSWORD = 'Guclu-Parola-123!';

    /**
     * @return list<array{0: string, 1: int, 2: int}>
     */
    public static function matrixProvider(): array
    {
        return [
            ['/yonetim/paketler', 200, 200],
            ['/yonetim/teklifler', 200, 200],
            ['/yonetim/siparisler', 200, 200],
            ['/yonetim/abonelikler', 200, 200],
            ['/yonetim/lisanslar', 200, 200],
            ['/yonetim/odemeler', 403, 200],
            ['/yonetim/webhook', 403, 200],
            ['/yonetim/uzlastirma', 403, 200],
            ['/yonetim/denetim', 403, 200],
            ['/yonetim/bolum/ayarlar', 403, 200],
            ['/yonetim/kurumlar/yeni', 403, 200],
        ];
    }

    /**
     * @dataProvider matrixProvider
     */
    public function testAdminAndSuperAdminMatrix(string $path, int $adminExpected, int $saExpected): void
    {
        $suffix = bin2hex(random_bytes(4));
        $client = static::createClient();
        $this->loginAs($client, 'matrix_admin_'.$suffix.'@example.com', UserRole::Admin);
        $client->request('GET', $path);
        self::assertResponseStatusCodeSame($adminExpected, \sprintf('Admin GET %s', $path));

        $client->restart();
        $this->loginAs($client, 'matrix_sa_'.$suffix.'@example.com', UserRole::SuperAdmin);
        $client->request('GET', $path);
        self::assertResponseStatusCodeSame($saExpected, \sprintf('SA GET %s', $path));
    }

    public function testInstitutionCreateSurfaceDeniedForAdmin(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $client = static::createClient();
        $this->loginAs($client, 'matrix_inst_admin_'.$suffix.'@example.com', UserRole::Admin);
        $client->request('GET', '/yonetim/kurumlar/yeni');
        self::assertResponseStatusCodeSame(403);

        // Create form posts to /yonetim/kurumlar (POST); GET /yeni is the form surface.
        $client->request('POST', '/yonetim/kurumlar', [
            'admin_institution_create' => [
                'name' => 'Matrix Kurum',
                'type' => 'school',
            ],
        ]);
        self::assertResponseStatusCodeSame(403);
    }

    private function loginAs(KernelBrowser $client, string $email, UserRole $role): User
    {
        $user = $this->createPrivilegedUser($email, $role);
        $crawler = $client->request('GET', '/giris');
        self::assertResponseIsSuccessful();
        $client->submit($crawler->selectButton('Giriş yap')->form([
            '_username' => $email,
            '_password' => self::PASSWORD,
        ]));
        $client->followRedirect();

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
}
