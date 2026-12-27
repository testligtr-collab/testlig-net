<?php

declare(strict_types=1);

namespace App\GoogleLogin;

use App\Dto\SecurityAuditContext;
use App\Entity\User;
use App\Entity\UserGoogleIdentity;
use App\Enum\RegistrationFlow;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Exception\DuplicateEmailException;
use App\FeatureFlag\FeatureFlag;
use App\FeatureFlag\FeatureFlags;
use App\Repository\UserRepository;
use App\Service\EmailNormalizer;
use App\Service\SecurityAuditRecorder;
use App\Service\UserAccountLifecycle;
use App\Service\UserFactory;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * Creates a Testlig account from a Google or personal Microsoft identity the provider has verified.
 * The pending identity lives only in the server-side session for a short time; the user picks
 * the account type (only the public registration flows) and accepts the terms on our page.
 */
final class GoogleSignup
{
    public const PENDING_TTL = 600;
    private const SESSION_KEY = 'google_signup_pending';

    public const GOOGLE = 'google';
    public const MICROSOFT = 'microsoft';

    public function __construct(
        private readonly GoogleLogin $google,
        private readonly \App\MicrosoftLogin\MicrosoftLogin $microsoft,
        private readonly FeatureFlags $flags,
        private readonly UserFactory $userFactory,
        private readonly UserRepository $users,
        private readonly EmailNormalizer $emails,
        private readonly UserAccountLifecycle $lifecycle,
        private readonly EntityManagerInterface $entityManager,
        private readonly SecurityAuditRecorder $audit,
        private readonly ClockInterface $clock,
    ) {
    }

    public function isOpen(string $provider = self::GOOGLE): bool
    {
        if (!$this->flags->isEnabled(FeatureFlag::Registration)) {
            return false;
        }

        return match ($provider) {
            self::GOOGLE => $this->flags->isEnabled(FeatureFlag::GoogleSignup) && $this->google->isAvailable(),
            self::MICROSOFT => $this->flags->isEnabled(FeatureFlag::MicrosoftSignup) && $this->microsoft->isAvailable(),
            default => false,
        };
    }

    public function remember(SessionInterface $session, GoogleSignupRequiredException|\App\MicrosoftLogin\MicrosoftSignupRequiredException $claims): void
    {
        $session->migrate(true);
        $session->set(self::SESSION_KEY, [
            'provider' => $claims instanceof GoogleSignupRequiredException ? self::GOOGLE : self::MICROSOFT,
            'sub' => $claims->sub,
            'email' => $claims->email,
            'given' => mb_substr(trim($claims->givenName), 0, 80),
            'family' => mb_substr(trim($claims->familyName), 0, 80),
            'at' => time(),
        ]);
    }

    /**
     * @return array{provider: string, sub: string, email: string, given: string, family: string}|null
     */
    public function pending(SessionInterface $session): ?array
    {
        $data = $session->get(self::SESSION_KEY);
        $provider = \is_array($data) ? ($data['provider'] ?? self::GOOGLE) : null;
        if (!\is_array($data) || !\in_array($provider, [self::GOOGLE, self::MICROSOFT], true) || !\is_string($data['sub'] ?? null) || !\is_string($data['email'] ?? null)
            || !\is_int($data['at'] ?? null) || time() - $data['at'] > self::PENDING_TTL) {
            $session->remove(self::SESSION_KEY);

            return null;
        }

        return [
            'provider' => $provider,
            'sub' => $data['sub'],
            'email' => $data['email'],
            'given' => \is_string($data['given'] ?? null) ? $data['given'] : '',
            'family' => \is_string($data['family'] ?? null) ? $data['family'] : '',
        ];
    }

    public function forget(SessionInterface $session): void
    {
        $session->remove(self::SESSION_KEY);
    }

    /**
     * @throws GoogleLoginException with a message for the user
     */
    public function complete(SessionInterface $session, RegistrationFlow $flow, string $firstName, string $lastName): User
    {
        $pending = $this->pending($session);
        if (null === $pending) {
            throw new GoogleLoginException('Kayıt süresi doldu. Lütfen yeniden dene.');
        }
        $provider = $pending['provider'];
        $name = self::GOOGLE === $provider ? 'Google' : 'Hotmail/Outlook';
        if (!$this->isOpen($provider)) {
            throw new GoogleLoginException($name.' ile kayıt şu an kapalı. E-postayla kaydolabilirsin.');
        }
        if (!\in_array($flow, RegistrationFlow::publicChoices(), true)) {
            throw new GoogleLoginException('Geçersiz hesap türü.');
        }
        $firstName = trim($firstName);
        $lastName = trim($lastName);
        if ('' === $firstName || '' === $lastName || mb_strlen($firstName) > 80 || mb_strlen($lastName) > 80) {
            throw new GoogleLoginException('Ad ve soyad zorunludur (en fazla 80 karakter).');
        }
        $linked = self::GOOGLE === $provider
            ? $this->entityManager->getRepository(UserGoogleIdentity::class)->findOneBy(['googleSub' => $pending['sub']])
            : $this->entityManager->getRepository(\App\Entity\UserMicrosoftIdentity::class)->findOneBy(['microsoftSub' => $pending['sub']]);
        if (null !== $linked
            || null !== $this->users->findOneByNormalizedEmail($this->emails->normalize($pending['email']))) {
            $this->forget($session);
            throw new GoogleLoginException('Bu '.$name.' hesabıyla zaten bir Testlig hesabı var. '.$name.' ile giriş yapabilirsin.');
        }

        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        try {
            $user = $this->entityManager->wrapInTransaction(function () use ($pending, $provider, $flow, $firstName, $lastName, $now): User {
                $user = $this->userFactory->create(
                    email: $pending['email'],
                    // No password is chosen; an unguessable one keeps "Şifremi unuttum" as the only way to set one.
                    plainPassword: bin2hex(random_bytes(32)),
                    firstName: $firstName,
                    lastName: $lastName,
                    initialRole: $flow->initialGlobalRole(),
                );
                $this->entityManager->persist($user);
                $this->entityManager->persist(self::GOOGLE === $provider
                    ? new UserGoogleIdentity($user, $pending['sub'], $now)
                    : new \App\Entity\UserMicrosoftIdentity($user, $pending['sub'], $now));
                $this->audit->record(new SecurityAuditContext(
                    action: SecurityAuditAction::UserRegistered,
                    actorType: SecurityAuditActorType::System,
                    outcome: SecurityAuditOutcome::Success,
                    subjectUser: $user,
                    metadata: [
                        'source' => $provider.'_signup',
                        'registration_flow' => $flow->value,
                        'new_roles' => $user->getRoles(),
                    ],
                ), false);
                $this->entityManager->flush();

                return $user;
            });
        } catch (DuplicateEmailException|UniqueConstraintViolationException) {
            $this->forget($session);
            throw new GoogleLoginException('Bu '.$name.' hesabıyla zaten bir Testlig hesabı var. '.$name.' ile giriş yapabilirsin.');
        }
        // The provider verified the address, so no verification mail is needed.
        $this->lifecycle->markEmailVerifiedAndActivate($user);
        $this->forget($session);
        $this->entityManager->refresh($user);

        return $user;
    }
}
