<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Enum\StaffSection;
use App\Enum\UserRole;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Rol bölümleri varsayılan olarak açıktır. Eski “yalnız kişiye özel izinle” davranışını sınayan
 * testler ilgili bölümü önce kapatır ve test sonunda temizler.
 */
final class RoleSectionsTestHelper
{
    public static function close(ContainerInterface $container, UserRole $role, StaffSection ...$sections): void
    {
        $connection = self::connection($container);
        foreach ($sections as $section) {
            $connection->executeStatement(
                'INSERT INTO role_section_settings (role_name, section, enabled, updated_at) VALUES (?, ?, 0, NOW()) ON DUPLICATE KEY UPDATE enabled = 0',
                [$role->value, $section->value],
            );
        }
    }

    public static function reset(ContainerInterface $container): void
    {
        $connection = self::connection($container);
        $connection->executeStatement('DELETE FROM role_section_settings');
    }

    private static function connection(ContainerInterface $container): Connection
    {
        $connection = $container->get(Connection::class);
        if (!$connection instanceof Connection) {
            throw new \LogicException('DBAL bağlantısı bulunamadı.');
        }

        return $connection;
    }
}
