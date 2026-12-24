<?php

declare(strict_types=1);

namespace App\Tigi;

use App\Entity\User;
use App\Entity\UserTigiPreference;
use App\Repository\UserTigiPreferenceRepository;
use App\Service\FreshUserLoader;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Uid\Uuid;

final class TigiPreferenceManager
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly FreshUserLoader $freshUsers,
        private readonly UserTigiPreferenceRepository $preferences,
    ) {
    }

    public function findFor(User $user): ?UserTigiPreference
    {
        return $this->preferences->findForUser($user);
    }

    public function save(Uuid $actorId, bool $showTigi, bool $showWhatsapp): void
    {
        $this->em->wrapInTransaction(function () use ($actorId, $showTigi, $showWhatsapp): void {
            $actor = $this->freshUsers->findFreshLockedUser($actorId, LockMode::PESSIMISTIC_WRITE);
            if (!$actor instanceof User) {
                throw new AccessDeniedHttpException();
            }
            $now = new \DateTimeImmutable('now');
            $row = $this->preferences->findForUser($actor);
            if ($row instanceof UserTigiPreference) {
                $row->revise($showTigi, $showWhatsapp, $now);
            } else {
                $this->em->persist(UserTigiPreference::create($actor, $showTigi, $showWhatsapp, $now));
            }
            $this->em->flush();
        });
    }
}
