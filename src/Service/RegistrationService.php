<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\RegistrationRequest;
use App\Dto\RegistrationResult;
use App\Dto\SecurityAuditContext;
use App\Entity\LegalConsent;
use App\Entity\User;
use App\Enum\AccountType;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Exception\DuplicateEmailException;
use App\Exception\RegistrationFailedException;
use App\Legal\LegalConsentRecorder;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * Public self-registration.
 *
 * Student/parent get those roles only. Teacher/institution paths create a base
 * ROLE_USER account — never ROLE_TEACHER / ROLE_INSTITUTION_MANAGER / admin roles.
 */
final class RegistrationService
{
    public function __construct(
        private readonly UserFactory $userFactory,
        private readonly EmailVerificationSenderInterface $verificationMailer,
        private readonly OutboundMailCapability $outboundMail,
        private readonly SecurityAuditRecorder $auditRecorder,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
        private readonly LegalConsentRecorder $legalConsents,
    ) {
    }

    public function register(RegistrationRequest $request): RegistrationResult
    {
        $flow = $request->flow;
        $initialRole = $flow->initialGlobalRole();
        $accountType = $flow->accountType();
        if (null !== $accountType) {
            $request->accountType = $accountType;
        }

        try {
            $user = $this->entityManager->wrapInTransaction(function () use ($request, $flow, $accountType, $initialRole): User {
                $user = $this->userFactory->create(
                    email: $request->email,
                    plainPassword: $request->plainPassword,
                    firstName: $request->firstName,
                    lastName: $request->lastName,
                    initialRole: $initialRole,
                );
                $this->entityManager->persist($user);
                // The registration form requires agreeTerms; keep which text versions were accepted.
                $this->legalConsents->recordCurrent($user, LegalConsent::CHANNEL_REGISTRATION);
                if ($request->guardianConsent) {
                    // Declared by the person registering (usually the parent) on the student form.
                    $this->legalConsents->recordGuardianDeclaration($user);
                }
                $metadata = [
                    'source' => 'registration',
                    'registration_flow' => $flow->value,
                    'new_roles' => $user->getRoles(),
                    'new_status' => $user->getStatus()->value,
                ];
                if ($accountType instanceof AccountType) {
                    $metadata['account_type'] = $accountType->value;
                }
                $this->auditRecorder->record(new SecurityAuditContext(
                    action: SecurityAuditAction::UserRegistered,
                    actorType: SecurityAuditActorType::System,
                    outcome: SecurityAuditOutcome::Success,
                    subjectUser: $user,
                    metadata: $metadata,
                ), false);
                $this->entityManager->flush();

                return $user;
            });
        } catch (DuplicateEmailException) {
            throw RegistrationFailedException::duplicateEmail();
        } catch (UniqueConstraintViolationException $exception) {
            $this->logger->notice('Registration unique constraint race on email.', [
                'exception_class' => $exception::class,
            ]);
            throw RegistrationFailedException::duplicateEmail();
        }

        $dispatched = false;
        if (!$this->outboundMail->canDeliver()) {
            $this->logger->critical('Verification email not sent: outbound mail is not configured.', [
                'user_id' => $user->getId()->toRfc4122(),
                'config_key' => $this->outboundMail->missingConfigurationKey(),
            ]);
        } else {
            try {
                $this->verificationMailer->sendVerificationEmail($user);
                $dispatched = true;
            } catch (TransportExceptionInterface $exception) {
                // Account remains pending_verification; user can use the resend flow when mail works.
                $this->logger->error('Verification email transport failed after registration.', [
                    'user_id' => $user->getId()->toRfc4122(),
                    'exception_class' => $exception::class,
                ]);
            }
        }

        return new RegistrationResult($user, $dispatched);
    }
}
