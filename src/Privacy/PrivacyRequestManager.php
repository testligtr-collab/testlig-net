<?php

declare(strict_types=1);

namespace App\Privacy;

use App\Dto\SecurityAuditContext;
use App\Entity\InstitutionMembership;
use App\Entity\PrivacyRequest;
use App\Entity\StudentProfile;
use App\Entity\User;
use App\Enum\InstitutionMembershipStatus;
use App\Enum\PrivacyRequestStatus;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Repository\PrivacyRequestRepository;
use App\Security\InstitutionAuthorizationCacheInvalidator;
use App\Service\ActiveVerifiedUserPolicy;
use App\Service\SecurityAuditRecorder;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * M33 KVKK erasure requests. The person asks; a Super Admin completes (anonymizes) or rejects.
 *
 * Anonymizing keeps the account row so test results, class statistics and audit references
 * stay consistent, but removes name, e-mail, phone, username, school details and school number,
 * ends institution memberships and makes sign-in impossible.
 */
final class PrivacyRequestManager
{
    public const EMAIL_DOMAIN = 'silinmis.testlig.invalid';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PrivacyRequestRepository $requests,
        private readonly ActiveVerifiedUserPolicy $actors,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly InstitutionAuthorizationCacheInvalidator $authCache,
        private readonly SecurityAuditRecorder $audit,
        private readonly ClockInterface $clock,
    ) {
    }

    public function requestErasure(User $user, string $note): PrivacyRequest
    {
        $latest = $this->requests->latestFor($user);
        if (null !== $latest && PrivacyRequestStatus::Open === $latest->getStatus()) {
            throw new PrivacyRequestException('Zaten incelenen bir silme talebin var.');
        }
        $note = trim((string) preg_replace('/\s+/u', ' ', $note));
        if (mb_strlen($note) > PrivacyRequest::NOTE_MAX || 1 === preg_match('/[<>]/', $note)) {
            throw new PrivacyRequestException('Not en fazla '.PrivacyRequest::NOTE_MAX.' karakter olabilir ve < > içeremez.');
        }
        $request = PrivacyRequest::erasure($user, '' === $note ? null : $note, $this->clock->now());
        $this->entityManager->persist($request);
        $this->record(SecurityAuditAction::PrivacyErasureRequested, $user, $user, $request, null);
        $this->entityManager->flush();

        return $request;
    }

    public function recordExport(User $user): void
    {
        $this->audit->record(new SecurityAuditContext(
            action: SecurityAuditAction::PrivacyDataExported,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $user,
            subjectUser: $user,
            metadata: ['source' => 'privacy_request_manager', 'reason_code' => 'self_service_export'],
            captureRequestHashes: false,
        ));
    }

    public function complete(User $actor, PrivacyRequest $request): void
    {
        $this->assertSuperAdmin($actor);
        if (PrivacyRequestStatus::Open !== $request->getStatus()) {
            throw new PrivacyRequestException('Bu talep zaten sonuçlandı.');
        }
        $user = $request->getUser();
        if ($user->getId()->equals($actor->getId())) {
            throw new PrivacyRequestException('Kendi hesabını buradan silemezsin.');
        }
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $this->entityManager->wrapInTransaction(function () use ($actor, $request, $user, $now): void {
            $placeholder = 'silindi-'.substr(str_replace('-', '', $user->getId()->toRfc4122()), 0, 16).'@'.self::EMAIL_DOMAIN;
            $user->anonymize($placeholder, $this->hasher->hashPassword($user, bin2hex(random_bytes(32))), $now);
            $profile = $this->entityManager->getRepository(StudentProfile::class)->findOneBy(['user' => $user]);
            if ($profile instanceof StudentProfile) {
                $profile->applyProfileDetails($profile->getGradeLevel(), null, null, null, $now, false);
                $profile->linkSchoolLocation(null, $now);
            }
            /** @var list<InstitutionMembership> $memberships */
            $memberships = $this->entityManager->getRepository(InstitutionMembership::class)->findBy(['user' => $user]);
            foreach ($memberships as $membership) {
                $membership->assignSchoolNumber(null, $now);
                if (InstitutionMembershipStatus::Ended !== $membership->getStatus()) {
                    try {
                        $membership->end($now);
                    } catch (\Throwable) {
                    }
                }
            }
            $request->close(PrivacyRequestStatus::Completed, $actor, 'Hesap anonimleştirildi.', $now);
            $this->record(SecurityAuditAction::PrivacyRequestCompleted, $actor, $user, $request, null);
            $this->entityManager->flush();
            foreach ($memberships as $membership) {
                $this->authCache->invalidateMembership($user->getId(), $membership->getInstitution()->getId());
            }
        });
    }

    public function reject(User $actor, PrivacyRequest $request, string $reason): void
    {
        $this->assertSuperAdmin($actor);
        if (PrivacyRequestStatus::Open !== $request->getStatus()) {
            throw new PrivacyRequestException('Bu talep zaten sonuçlandı.');
        }
        $reason = trim((string) preg_replace('/\s+/u', ' ', $reason));
        if ('' === $reason || mb_strlen($reason) > PrivacyRequest::NOTE_MAX || 1 === preg_match('/[<>]/', $reason)) {
            throw new PrivacyRequestException('Ret gerekçesi yazılmalı (en fazla '.PrivacyRequest::NOTE_MAX.' karakter, < > olmadan).');
        }
        $request->close(PrivacyRequestStatus::Rejected, $actor, $reason, $this->clock->now());
        $this->record(SecurityAuditAction::PrivacyRequestRejected, $actor, $request->getUser(), $request, null);
        $this->entityManager->flush();
    }

    public function canManage(User $actor): bool
    {
        return $this->actors->isActiveVerifiedSuperAdmin($actor);
    }

    private function assertSuperAdmin(User $actor): void
    {
        if (!$this->canManage($actor)) {
            throw new PrivacyRequestException('Bu işlem yalnız süper admin içindir.');
        }
    }

    private function record(SecurityAuditAction $action, User $actor, User $subject, PrivacyRequest $request, ?string $reason): void
    {
        $this->audit->record(new SecurityAuditContext(
            action: $action,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $actor,
            subjectUser: $subject,
            metadata: [
                'source' => 'privacy_request_manager',
                'reason_code' => $reason ?? $action->value,
                'request_id' => $request->getId()->toRfc4122(),
                'new_status' => $request->getStatus()->value,
            ],
            captureRequestHashes: false,
        ), false);
    }
}
