<?php

declare(strict_types=1);

namespace App\Service\Admin;

use App\Entity\User;
use App\Enum\SecurityAuditAction;
use App\Security\AdminAuthorization;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * "Son değişiklikler" for the package detail page, read from the append-only security audit log.
 *
 * The audit log is SUPER_ADMIN-only; for every other actor this returns an empty list
 * so the page simply does not print the section.
 */
final class AdminPackageChangeLog
{
    /**
     * @var array<string, string>
     */
    private const TITLES = [
        'access_package_created' => 'Paket oluşturuldu',
        'access_package_updated' => 'Paket bilgileri güncellendi',
        'access_package_activated' => 'Paket satışa açıldı',
        'access_package_retired' => 'Paketin satışı durduruldu',
        'access_package_deleted' => 'Paket silindi',
        'access_package_version_created' => 'Yeni paket sürümü hazırlandı',
        'access_package_version_updated' => 'Paket sürümü güncellendi',
        'access_package_version_activated' => 'Paket sürümü yayına alındı',
        'access_package_version_superseded' => 'Eski sürümün yerine yenisi geçti',
        'access_package_grant_added' => 'Pakete içerik eklendi',
        'access_package_grant_removed' => 'Paketten içerik çıkarıldı',
        'commercial_offer_created' => 'Yeni teklif eklendi',
        'commercial_offer_updated' => 'Teklif güncellendi',
        'commercial_offer_activated' => 'Teklif satışa açıldı',
        'commercial_offer_retired' => 'Teklifin satışı durduruldu',
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AdminAuthorization $authorization,
    ) {
    }

    /**
     * @return list<array{title: string, detail: string, at: \DateTimeImmutable}>
     */
    public function recent(Uuid $actorId, Uuid $packageId, int $limit = 5): array
    {
        $actor = $this->em->find(User::class, $actorId);
        if (!$actor instanceof User || !$this->authorization->canViewSecurityAudit($actor)) {
            return [];
        }

        $rows = $this->em->getConnection()->fetchAllAssociative(
            "SELECT action, occurred_at, metadata FROM security_audit_events
             WHERE action IN (:actions)
               AND JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.package_id')) = :package
             ORDER BY occurred_at DESC, id ASC
             LIMIT :limit",
            [
                'actions' => array_keys(self::TITLES),
                'package' => $packageId->toRfc4122(),
                'limit' => max(1, min(20, $limit)),
            ],
            [
                'actions' => ArrayParameterType::STRING,
                'package' => ParameterType::STRING,
                'limit' => ParameterType::INTEGER,
            ],
        );

        $events = [];
        foreach ($rows as $row) {
            $action = (string) $row['action'];
            if (null === SecurityAuditAction::tryFrom($action)) {
                continue;
            }
            $events[] = [
                'title' => self::TITLES[$action] ?? 'Değişiklik yapıldı',
                'detail' => $this->detail($action, $row['metadata']),
                'at' => new \DateTimeImmutable((string) $row['occurred_at'], new \DateTimeZone('UTC')),
            ];
        }

        return $events;
    }

    private function detail(string $action, mixed $rawMetadata): string
    {
        if (!str_starts_with($action, 'commercial_offer_') || !\is_string($rawMetadata)) {
            return '';
        }
        try {
            $metadata = json_decode($rawMetadata, true, 8, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return '';
        }
        $code = \is_array($metadata) ? ($metadata['code'] ?? null) : null;

        return \is_string($code) && '' !== $code && mb_strlen($code) <= 64 ? $code : '';
    }
}
