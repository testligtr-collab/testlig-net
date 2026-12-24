<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\TigiSetting;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TigiSetting>
 */
class TigiSettingRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TigiSetting::class);
    }

    public function findCurrent(): ?TigiSetting
    {
        $setting = $this->findOneBy(['settingsKey' => TigiSetting::DEFAULT_KEY]);

        return $setting instanceof TigiSetting ? $setting : null;
    }
}
