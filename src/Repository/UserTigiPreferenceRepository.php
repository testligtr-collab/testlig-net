<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\User;
use App\Entity\UserTigiPreference;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<UserTigiPreference>
 */
class UserTigiPreferenceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, UserTigiPreference::class);
    }

    public function findForUser(User $user): ?UserTigiPreference
    {
        $row = $this->find($user);

        return $row instanceof UserTigiPreference ? $row : null;
    }
}
