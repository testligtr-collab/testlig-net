<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\SitePage;
use App\Entity\User;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\PlatformSettings\PlatformSettingsProvider;
use App\Repository\UserRepository;
use App\Service\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Shared helpers for M32 platform settings tests. Always call cleanupPlatformSettings() in
 * setUp and tearDown: a leftover maintenance row would answer every other test with 503.
 */
trait PlatformSettingsTestSupport
{
    private function browser(): KernelBrowser
    {
        self::ensureKernelShutdown();

        return static::createClient();
    }

    private function createUser(string $email, UserRole $role, bool $verified = true): User
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var UserFactory $factory */
        $factory = static::getContainer()->get(UserFactory::class);
        $initial = $role->isPrivilegedBootstrapRole() ? UserRole::Teacher : $role;
        $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', 'Ad', 'Yonetici', $initial);
        if ($verified) {
            $user->markEmailVerified(new \DateTimeImmutable('2026-01-01 00:00:00'));
            $user->transitionTo(UserStatus::Active);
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

    private function loggedInClient(User $user): KernelBrowser
    {
        $client = $this->browser();
        $client->loginUser($user);

        return $client;
    }

    /**
     * $overrides['feature_flags'] may be an array (encoded as JSON), a raw string (e.g. corrupt JSON) or null.
     *
     * @param array<string, mixed> $overrides
     */
    private function seedSettingsRow(array $overrides = []): void
    {
        $row = $overrides + [
            'maintenance_enabled' => 0,
            'maintenance_message' => '',
            'banner_enabled' => 0,
            'banner_text' => '',
            'banner_tone' => 'info',
            'banner_link_page_id' => null,
            'banner_starts_at' => null,
            'banner_ends_at' => null,
            'feature_flags' => null,
            'upload_storage_provider' => null,
            'version' => 1,
        ];
        $conn = $this->platformConnection();
        $conn->executeStatement('DELETE FROM platform_settings');
        $conn->executeStatement(
            'INSERT INTO platform_settings
                (id, settings_key, maintenance_enabled, maintenance_message, banner_enabled, banner_text, banner_tone,
                 banner_link_page_id, banner_starts_at, banner_ends_at, feature_flags, upload_storage_provider, version, updated_by_id, created_at, updated_at)
             VALUES (UNHEX(REPLACE(UUID(), \'-\', \'\')), \'platform\', :me, :mm, :be, :bt, :tone, :link, :starts, :ends, :flags, :provider, :version, NULL, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
            [
                'me' => $row['maintenance_enabled'],
                'mm' => $row['maintenance_message'],
                'be' => $row['banner_enabled'],
                'bt' => $row['banner_text'],
                'tone' => $row['banner_tone'],
                'link' => null !== $row['banner_link_page_id'] ? Uuid::fromString((string) $row['banner_link_page_id'])->toBinary() : null,
                'starts' => $row['banner_starts_at'],
                'ends' => $row['banner_ends_at'],
                'flags' => \is_array($row['feature_flags']) ? json_encode($row['feature_flags'], \JSON_THROW_ON_ERROR) : $row['feature_flags'],
                'provider' => $row['upload_storage_provider'],
                'version' => $row['version'],
            ],
            ['link' => \Doctrine\DBAL\ParameterType::BINARY],
        );
        $this->invalidatePlatformCache();
    }

    private function createSitePage(User $author, string $slug, bool $published): SitePage
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $now = new \DateTimeImmutable('2026-01-02 10:00:00', new \DateTimeZone('UTC'));
        $author = $em->getReference(User::class, $author->getId());
        \assert($author instanceof User);
        $page = SitePage::createDraft($author, 'Sentetik '.$slug, $slug, 'Sentetik sayfa özeti burada yer alır.', 'Sentetik sayfa gövde metni burada yer alır ve yeterince uzundur.', $now);
        if ($published) {
            $page->markPublished($author, $now);
        }
        $em->persist($page);
        $em->flush();
        $em->getConnection()->close();
        self::ensureKernelShutdown();

        return $page;
    }

    private function platformConnection(): \Doctrine\DBAL\Connection
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em->getConnection();
    }

    private function invalidatePlatformCache(): void
    {
        $cache = static::getContainer()->get('cache.app');
        if ($cache instanceof CacheInterface) {
            $cache->delete(PlatformSettingsProvider::CACHE_KEY);
        }
    }

    private function cleanupPlatformSettings(string $emailLike = 'platform_%@example.com'): void
    {
        try {
            self::ensureKernelShutdown();
            self::bootKernel();
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $conn = $em->getConnection();
            $schema = $conn->createSchemaManager();
            if ($schema->tablesExist(['platform_settings'])) {
                $conn->executeStatement('DELETE FROM platform_settings');
            }
            $this->invalidatePlatformCache();
            if ($schema->tablesExist(['storage_connection_probes'])) {
                $conn->executeStatement('DELETE FROM storage_connection_probes');
            }
            if ($schema->tablesExist(['storage_credential'])) {
                $conn->executeStatement('DELETE FROM storage_credential');
            }
            $cache = static::getContainer()->get('cache.app');
            if ($cache instanceof CacheInterface) {
                $cache->delete(\App\Storage\StorageCredentialSource::CACHE_KEY);
            }
            if ($schema->tablesExist(['security_audit_events'])) {
                $conn->executeStatement("DELETE FROM security_audit_events WHERE action IN ('platform_settings_updated', 'storage_connection_tested', 'storage_credentials_changed', 'turnstile_credentials_changed')");
            }
            if ($schema->tablesExist(['site_pages'])) {
                $conn->executeStatement("DELETE FROM site_pages WHERE slug LIKE 'ps-%'");
            }
            if ($schema->tablesExist(['users'])) {
                $conn->executeStatement('DELETE FROM users WHERE normalized_email LIKE :like', ['like' => $emailLike]);
            }
            if ($conn->isConnected()) {
                $conn->close();
            }
            self::ensureKernelShutdown();
        } catch (\Throwable) {
        }
    }
}
