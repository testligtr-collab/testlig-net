<?php

declare(strict_types=1);

namespace App\Legal;

use App\Entity\LegalConsent;
use App\Entity\User;
use App\Repository\LegalConsentRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

final class LegalConsentRecorder
{
    public function __construct(
        private readonly LegalDocumentVersions $versions,
        private readonly LegalConsentRepository $consents,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
    }

    public function hasAcceptedCurrent(User $user): bool
    {
        $accepted = $this->consents->acceptedPairs($user);
        foreach ($this->versions->current() as $key => $item) {
            if (!\in_array($key.'|'.$item['version'], $accepted, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Persists acceptance rows for the current text versions the user has not accepted yet.
     * Does not flush; the caller decides the transaction.
     */
    public function recordCurrent(User $user, string $channel): void
    {
        $accepted = $this->entityManager->contains($user) && !$this->entityManager->getUnitOfWork()->isScheduledForInsert($user)
            ? $this->consents->acceptedPairs($user)
            : [];
        $now = $this->clock->now();
        foreach ($this->versions->current() as $key => $item) {
            if (\in_array($key.'|'.$item['version'], $accepted, true)) {
                continue;
            }
            $this->entityManager->persist(new LegalConsent($user, $key, $item['version'], $item['digest'], $channel, $now));
        }
    }
}
