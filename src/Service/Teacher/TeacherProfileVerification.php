<?php

declare(strict_types=1);

namespace App\Service\Teacher;

use App\Dto\SecurityAuditContext;
use App\Entity\TeacherProfessionalProfile;
use App\Entity\User;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Service\ActiveVerifiedUserPolicy;
use App\Service\SecurityAuditRecorder;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * M07 profil onayı: a SuperAdmin marks a teacher's professional profile (branch, grades, school)
 * as checked, or takes the mark back. The mark gives no role, membership or access; it is only shown.
 */
final class TeacherProfileVerification
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ActiveVerifiedUserPolicy $activeUsers,
        private readonly SecurityAuditRecorder $audit,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @throws \DomainException with a Turkish message
     */
    public function set(User $actor, Uuid $teacherId, bool $verified): void
    {
        if (!$this->activeUsers->isActiveVerifiedSuperAdmin($actor)) {
            throw new \DomainException('Profil onayını yalnız Süper Yönetici değiştirebilir.');
        }
        $profile = $this->entityManager->getRepository(TeacherProfessionalProfile::class)->findOneBy(['user' => $teacherId]);
        if (!$profile instanceof TeacherProfessionalProfile) {
            throw new \DomainException('Bu öğretmenin kayıtlı mesleki profili yok; onaylanacak bir şey bulunmuyor.');
        }
        $verified ? $profile->verify($actor, \DateTimeImmutable::createFromInterface($this->clock->now())) : $profile->clearVerification();
        $this->audit->record(new SecurityAuditContext(
            action: $verified ? SecurityAuditAction::TeacherProfileVerified : SecurityAuditAction::TeacherProfileUnverified,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $actor,
            metadata: [
                'resource_type' => 'teacher_professional_profile',
                'resource_id' => $profile->getId()->toRfc4122(),
            ],
            captureRequestHashes: false,
        ), false);
        $this->entityManager->flush();
    }
}
