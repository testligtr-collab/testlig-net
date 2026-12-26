<?php

declare(strict_types=1);

namespace App\Trial;

use App\Dto\SecurityAuditContext;
use App\Entity\AccessLicense;
use App\Entity\AccessPackage;
use App\Entity\TrialReminder;
use App\Entity\TrialSettings;
use App\Entity\User;
use App\Enum\AccessLicenseSourceType;
use App\Enum\AccessLicenseStatus;
use App\Enum\AccessPackageTargetType;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Repository\AccessPackageVersionRepository;
use App\Service\AccessLicenseManager;
use App\Service\ActiveVerifiedUserPolicy;
use App\Service\SecurityAuditRecorder;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * M01 deneme üyeliği (Hüseyin, 25.12.2026).
 */
final class TrialMembership
{
    public const REASON = 'trial_membership';
    public const REMINDER_WINDOW = '+2 days';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly AccessPackageVersionRepository $versions,
        private readonly AccessLicenseManager $licenses,
        private readonly ActiveVerifiedUserPolicy $activeUsers,
        private readonly SecurityAuditRecorder $audit,
        private readonly ClockInterface $clock,
    ) {
    }

    public function settings(): TrialSettings
    {
        return $this->entityManager->find(TrialSettings::class, TrialSettings::KEY) ?? new TrialSettings();
    }

    /**
     * Individual packages that can be licensed now (active, with an active version).
     *
     * @return list<AccessPackage>
     */
    public function packageChoices(): array
    {
        /** @var list<AccessPackage> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('p')
            ->from(AccessPackage::class, 'p')
            ->andWhere('p.targetType = :t')->setParameter('t', AccessPackageTargetType::Individual)
            ->orderBy('p.name', 'ASC')
            ->getQuery()
            ->getResult();

        return array_values(array_filter($rows, fn (AccessPackage $p): bool => $p->getStatus()->allowsNewLicense() && null !== $this->versions->findActiveForPackage($p->getId())));
    }

    public function save(User $actor, bool $enabled, string $packageId, int $days): void
    {
        if (!$this->activeUsers->isActiveVerifiedSuperAdmin($actor)) {
            throw new TrialException('Bu ayarı yalnız Süper Yönetici değiştirebilir.');
        }
        if ($days < TrialSettings::MIN_DAYS || $days > TrialSettings::MAX_DAYS) {
            throw new TrialException('Deneme süresi 1 ile 30 gün arasında olmalı.');
        }
        $package = null;
        if ('' !== $packageId) {
            foreach ($this->packageChoices() as $choice) {
                if ($choice->getId()->toRfc4122() === $packageId) {
                    $package = $choice;
                }
            }
            if (null === $package) {
                throw new TrialException('Seçilen paket deneme için uygun değil.');
            }
        }
        if ($enabled && null === $package) {
            throw new TrialException('Denemeyi açmak için bir paket seç.');
        }
        $settings = $this->entityManager->find(TrialSettings::class, TrialSettings::KEY);
        if (!$settings instanceof TrialSettings) {
            $settings = new TrialSettings();
            $this->entityManager->persist($settings);
        }
        $settings->update($enabled, $package, $days, $actor, \DateTimeImmutable::createFromInterface($this->clock->now()));
        $this->audit->record(new SecurityAuditContext(
            action: SecurityAuditAction::TrialSettingsUpdated,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $actor,
            metadata: [
                'source' => 'trial_membership',
                'reason_code' => 'trial_settings_update',
                'enabled' => $enabled,
                'package_id' => $package?->getId()->toRfc4122(),
                'trial_days' => $settings->getDays(),
            ],
            captureRequestHashes: false,
        ), false);
        $this->entityManager->flush();
    }

    /**
     * Gives the trial once to a self-registered student. Returns the license, or null when the trial
     * is off, the student is not eligible or already had one.
     */
    public function grantIfEligible(User $student): ?AccessLicense
    {
        $settings = $this->settings();
        $package = $settings->getPackage();
        $actor = $settings->getConfiguredBy();
        if (!$settings->isEnabled() || null === $package || null === $actor) {
            return null;
        }
        if ($student->isInstitutionManaged() || !\in_array('ROLE_STUDENT', $student->getRoles(), true)) {
            return null;
        }
        if (!$this->activeUsers->isActiveVerifiedSuperAdmin($actor)) {
            return null;
        }
        if (null !== $this->existing($student->getId())) {
            return null;
        }
        $version = $this->versions->findActiveForPackage($package->getId());
        if (null === $version) {
            return null;
        }
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $license = $this->licenses->createUserLicense(
            $version,
            $student,
            $actor,
            AccessLicenseSourceType::Promotion,
            $now,
            $now->modify('+'.$settings->getDays().' days'),
            self::REASON,
            self::reference($student->getId()),
        );

        return $this->licenses->activate($license, $actor, self::REASON);
    }

    /**
     * @return array{package: string, ends: \DateTimeImmutable, days_left: int}|null the active trial, if any
     */
    public function status(User $student): ?array
    {
        $license = $this->existing($student->getId());
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        if (null === $license || AccessLicenseStatus::Active !== $license->getStatus() || $license->getValidUntil() <= $now) {
            return null;
        }

        return [
            'package' => $license->getPackage()->getName(),
            'ends' => $license->getValidUntil(),
            'days_left' => max(1, (int) ceil(($license->getValidUntil()->getTimestamp() - $now->getTimestamp()) / 86400)),
        ];
    }

    /**
     * The student's trial has run out (it existed and is no longer usable). The dashboard then
     * shows a short "trial ended" note instead of the days-left line.
     */
    public function hasEnded(User $student): bool
    {
        $license = $this->existing($student->getId());
        if (null === $license) {
            return false;
        }
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());

        return AccessLicenseStatus::Active !== $license->getStatus() || $license->getValidUntil() <= $now;
    }

    /**
     * Active trial licenses that end within {@see self::REMINDER_WINDOW} and have not been reminded yet.
     *
     * @return list<AccessLicense>
     */
    public function dueReminders(int $limit = 500): array
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        /** @var list<AccessLicense> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('l')
            ->from(AccessLicense::class, 'l')
            ->leftJoin(TrialReminder::class, 'r', 'WITH', 'r.license = l')
            ->where('l.externalReference LIKE :prefix')
            ->andWhere('l.status = :active')
            ->andWhere('l.validUntil > :now')
            ->andWhere('l.validUntil <= :until')
            ->andWhere('r.license IS NULL')
            ->setParameter('prefix', 'trial:%')
            ->setParameter('active', AccessLicenseStatus::Active)
            ->setParameter('now', $now)
            ->setParameter('until', $now->modify(self::REMINDER_WINDOW))
            ->orderBy('l.validUntil', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    public function markReminded(AccessLicense $license): void
    {
        $this->entityManager->persist(new TrialReminder($license, \DateTimeImmutable::createFromInterface($this->clock->now())));
        $this->entityManager->flush();
    }

    public static function reference(Uuid $userId): string
    {
        return 'trial:'.$userId->toRfc4122();
    }

    private function existing(Uuid $userId): ?AccessLicense
    {
        return $this->entityManager->getRepository(AccessLicense::class)->findOneBy(['externalReference' => self::reference($userId)]);
    }
}
