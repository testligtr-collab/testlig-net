<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\RoleSectionSetting;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<RoleSectionSetting>
 */
final class RoleSectionSettingRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RoleSectionSetting::class);
    }

    /**
     * @return array<string, bool> "rol|bölüm" => açık mı
     */
    public function stateMap(): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative('SELECT role_name, section, enabled FROM role_section_settings');
        $map = [];
        foreach ($rows as $row) {
            $map[$row['role_name'].'|'.$row['section']] = (bool) $row['enabled'];
        }

        return $map;
    }

    public function lastChange(): ?RoleSectionSetting
    {
        return $this->findOneBy([], ['updatedAt' => 'DESC']);
    }
}
