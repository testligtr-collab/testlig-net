<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\UserAccountOrigin;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Exception\InvalidUserTransitionException;
use App\Exception\PhoneVerificationException;
use App\Repository\UserRepository;
use App\Service\PhoneNormalizer;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Central authentication account.
 *
 * Global roles live here. Institution / classroom / teacher-student memberships
 * will be modelled as separate domain relations in later phases.
 *
 * Controllers must not call mutation methods directly. Prefer application services
 * (UserFactory, UserGlobalRoleManager, and future status/password services with audit).
 * Native PHP session serialization is left to the framework default (no custom
 * __serialize/__unserialize); Symfony Serializer #[Ignore] only affects API/JSON output.
 */
#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: 'users')]
#[ORM\UniqueConstraint(name: 'uniq_users_normalized_email', columns: ['normalized_email'])]
#[ORM\UniqueConstraint(name: 'uniq_users_normalized_phone', columns: ['normalized_phone'])]
#[ORM\UniqueConstraint(name: 'uniq_users_username', columns: ['username'])]
#[ORM\UniqueConstraint(name: 'uniq_users_member_code', columns: ['member_code'])]
#[ORM\Index(name: 'idx_users_email', columns: ['email'])]
#[ORM\HasLifecycleCallbacks]
#[UniqueEntity(fields: ['normalizedEmail'], message: 'This email is already registered.')]
class User implements UserInterface, PasswordAuthenticatedUserInterface, EquatableInterface
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\Column(length: 180)]
    #[Assert\NotBlank]
    #[Assert\Email]
    #[Assert\Length(max: 180)]
    private string $email;

    #[ORM\Column(name: 'normalized_email', length: 180)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 180)]
    private string $normalizedEmail;

    #[ORM\Column]
    #[Ignore]
    private string $password;

    #[ORM\Column(length: 100)]
    #[Assert\NotBlank]
    #[Assert\Length(min: 1, max: 100)]
    private string $firstName;

    #[ORM\Column(length: 100)]
    #[Assert\NotBlank]
    #[Assert\Length(min: 1, max: 100)]
    private string $lastName;

    /**
     * Stored Symfony role strings (without relying on RoleHierarchy expansion).
     *
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON)]
    #[Ignore]
    private array $globalRoles = [];

    #[ORM\Column(length: 32, enumType: UserStatus::class)]
    #[Ignore]
    private UserStatus $status;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $emailVerifiedAt = null;

    /**
     * Display phone. Only set together with normalizedPhone + phoneVerifiedAt after OTP bind.
     */
    #[ORM\Column(length: 32, nullable: true)]
    private ?string $phone = null;

    /**
     * Canonical E.164 Turkey mobile (+905XXXXXXXXX). Unique when not null.
     */
    #[ORM\Column(name: 'normalized_phone', length: 20, nullable: true)]
    private ?string $normalizedPhone = null;

    #[ORM\Column(name: 'phone_verified_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $phoneVerifiedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastLoginAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $passwordChangedAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column(length: 16)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 16)]
    #[Assert\Regex(pattern: '/^[a-z]{2}_[A-Z]{2}$/', message: 'Locale must look like tr_TR.')]
    private string $locale = 'tr_TR';

    #[ORM\Column(length: 64)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 64)]
    #[Assert\Timezone]
    private string $timezone = 'Europe/Istanbul';

    /**
     * Placeholder mailbox domain for institution-managed accounts. The .invalid TLD is
     * reserved (RFC 2606) and never routable; mail to it is dropped before sending.
     */
    public const MANAGED_EMAIL_DOMAIN = 'ogrenci.testlig.invalid';

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $username = null;

    /** M02 üye kodu: "TL" + 7 digits, stored without the dash; shown as TL-1234567. */
    #[ORM\Column(name: 'member_code', length: 12, nullable: true)]
    private ?string $memberCode = null;

    #[ORM\Column(name: 'account_origin', length: 32, enumType: UserAccountOrigin::class, options: ['default' => 'self_service'])]
    private UserAccountOrigin $accountOrigin = UserAccountOrigin::SelfService;

    private function __construct(
        string $email,
        string $normalizedEmail,
        string $firstName,
        string $lastName,
        string $passwordHash,
        UserRole $initialRole,
        ?Uuid $id = null,
    ) {
        $this->id = $id ?? new UuidV7();
        $this->email = $email;
        $this->normalizedEmail = $normalizedEmail;
        $this->firstName = $firstName;
        $this->lastName = $lastName;
        $this->password = $passwordHash;
        $this->status = UserStatus::PendingVerification;
        $this->setGlobalRoles([$initialRole]);
        $now = new \DateTimeImmutable('now');
        $this->passwordChangedAt = $now;
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    /**
     * Low-level constructor wrapper for UserFactory / persistence layer.
     *
     * Application code must use App\Service\UserFactory instead of calling this
     * from controllers or forms (no mass assignment / denormalization path).
     *
     * @internal
     */
    public static function create(
        string $email,
        string $normalizedEmail,
        string $firstName,
        string $lastName,
        string $passwordHash,
        UserRole $initialRole,
        ?Uuid $id = null,
    ): self {
        return new self($email, $normalizedEmail, $firstName, $lastName, $passwordHash, $initialRole, $id);
    }

    public static function managedEmailFor(string $normalizedUsername): string
    {
        return $normalizedUsername.'@'.self::MANAGED_EMAIL_DOMAIN;
    }

    public static function isManagedPlaceholderEmail(string $email): bool
    {
        return str_ends_with(mb_strtolower($email, 'UTF-8'), '@'.self::MANAGED_EMAIL_DOMAIN);
    }

    public function getUsername(): ?string
    {
        return $this->username;
    }

    public function getMemberCode(): ?string
    {
        return $this->memberCode;
    }

    /** Display form, e.g. TL-1234567. */
    public function getMemberCodeDisplay(): ?string
    {
        return null === $this->memberCode ? null : substr($this->memberCode, 0, 2).'-'.substr($this->memberCode, 2);
    }

    /**
     * @internal MemberCodeService only
     */
    public function assignMemberCode(string $code): void
    {
        if (null !== $this->memberCode) {
            return;
        }
        $this->memberCode = $code;
        $this->touch();
    }

    public function getAccountOrigin(): UserAccountOrigin
    {
        return $this->accountOrigin;
    }

    public function isDemo(): bool
    {
        return UserAccountOrigin::Demo === $this->accountOrigin;
    }

    /**
     * @internal DemoAccountProvisioner only
     */
    public function markDemo(): void
    {
        $this->accountOrigin = UserAccountOrigin::Demo;
        $this->touch();
    }

    public function isInstitutionManaged(): bool
    {
        return UserAccountOrigin::InstitutionManaged === $this->accountOrigin;
    }

    /**
     * False for institution-managed accounts that still use the placeholder mailbox.
     */
    public function hasDeliverableEmail(): bool
    {
        return !self::isManagedPlaceholderEmail($this->email);
    }

    /**
     * @internal UserFactory only
     */
    public function markInstitutionManaged(string $normalizedUsername): void
    {
        $this->username = $normalizedUsername;
        $this->accountOrigin = UserAccountOrigin::InstitutionManaged;
        $this->touch();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getNormalizedEmail(): string
    {
        return $this->normalizedEmail;
    }

    /**
     * @see UserInterface
     *
     * @return non-empty-string
     */
    public function getUserIdentifier(): string
    {
        if ('' === $this->normalizedEmail) {
            throw new \LogicException('User identifier (normalized email) must not be empty.');
        }

        return $this->normalizedEmail;
    }

    public function getFirstName(): string
    {
        return $this->firstName;
    }

    public function getLastName(): string
    {
        return $this->lastName;
    }

    /**
     * @return list<string>
     */
    public function getRoles(): array
    {
        $roles = $this->globalRoles;
        $roles[] = UserRole::User->value;
        $roles = array_values(array_unique($roles));
        sort($roles);

        return $roles;
    }

    /**
     * @return list<UserRole>
     */
    public function getGlobalRoleEnums(): array
    {
        $roles = [];
        foreach ($this->globalRoles as $role) {
            $roles[] = UserRole::from($role);
        }

        return $roles;
    }

    /**
     * Replaces stored global roles (enum-only). Prefer UserGlobalRoleManager from app code.
     *
     * @param list<mixed> $roles
     */
    #[Ignore]
    public function setGlobalRoles(array $roles): void
    {
        $values = [];
        foreach ($roles as $role) {
            if (!$role instanceof UserRole) {
                throw InvalidUserTransitionException::forRole('Only UserRole enum values are allowed.');
            }
            if (UserRole::User === $role) {
                continue;
            }
            $values[] = $role->value;
        }

        $values = array_values(array_unique($values));
        sort($values);
        $this->globalRoles = $values;
        $this->touch();
    }

    /**
     * Adds one global role. Prefer UserGlobalRoleManager from app code.
     */
    #[Ignore]
    public function addGlobalRole(UserRole $role): void
    {
        if (UserRole::User === $role) {
            return;
        }

        $roles = $this->getGlobalRoleEnums();
        $roles[] = $role;
        $this->setGlobalRoles($roles);
    }

    public function getStatus(): UserStatus
    {
        return $this->status;
    }

    /**
     * Applies an allowed status transition. Future app services should wrap this with audit logging.
     */
    #[Ignore]
    public function transitionTo(UserStatus $status): void
    {
        if (!$this->status->canTransitionTo($status)) {
            throw InvalidUserTransitionException::forStatus($this->status, $status);
        }

        $this->status = $status;
        $this->touch();
    }

    public function getEmailVerifiedAt(): ?\DateTimeImmutable
    {
        return $this->emailVerifiedAt;
    }

    public function markEmailVerified(?\DateTimeImmutable $at = null): void
    {
        $this->emailVerifiedAt = $at ?? new \DateTimeImmutable('now');
        $this->touch();
    }

    public function getPhone(): ?string
    {
        return $this->phone;
    }

    public function getNormalizedPhone(): ?string
    {
        return $this->normalizedPhone;
    }

    public function getPhoneVerifiedAt(): ?\DateTimeImmutable
    {
        return $this->phoneVerifiedAt;
    }

    public function hasVerifiedPhone(): bool
    {
        return null !== $this->normalizedPhone
            && null !== $this->phone
            && null !== $this->phoneVerifiedAt;
    }

    /**
     * Binds a verified phone after successful OTP. Controllers must not call this —
     * prefer a future PhoneVerificationClaimManager (2.22.2b).
     *
     * @internal
     */
    #[Ignore]
    public function bindVerifiedPhone(string $phone, string $normalizedPhone, \DateTimeImmutable $verifiedAt): void
    {
        $display = trim($phone);
        if (1 !== preg_match(PhoneNormalizer::CANONICAL_PATTERN, $normalizedPhone)
            || 1 !== preg_match(PhoneNormalizer::CANONICAL_PATTERN, $display)
            || $display !== $normalizedPhone) {
            throw PhoneVerificationException::phoneInvariant();
        }

        $this->phone = $display;
        $this->normalizedPhone = $normalizedPhone;
        $this->phoneVerifiedAt = $verifiedAt;
        $this->touch();
    }

    public function getLastLoginAt(): ?\DateTimeImmutable
    {
        return $this->lastLoginAt;
    }

    public function recordLogin(?\DateTimeImmutable $at = null): void
    {
        $this->lastLoginAt = $at ?? new \DateTimeImmutable('now');
        $this->touch();
    }

    public function getPasswordChangedAt(): \DateTimeImmutable
    {
        return $this->passwordChangedAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getLocale(): string
    {
        return $this->locale;
    }

    public function setLocale(string $locale): void
    {
        $this->locale = $locale;
        $this->touch();
    }

    public function getTimezone(): string
    {
        return $this->timezone;
    }

    public function setTimezone(string $timezone): void
    {
        $this->timezone = $timezone;
        $this->touch();
    }

    #[Ignore]
    public function getPassword(): string
    {
        return $this->password;
    }

    /**
     * Stores an already-hashed password. Prefer UserFactory / PasswordManager with audit.
     *
     * @param \DateTimeImmutable|null $changedAt when null, uses "now" and advances past prior value if needed
     */
    #[Ignore]
    public function setPassword(string $hashedPassword, ?\DateTimeImmutable $changedAt = null): void
    {
        $this->password = $hashedPassword;
        $candidate = $changedAt ?? new \DateTimeImmutable('now');
        $candidate = self::toSecondPrecision($candidate);
        $previous = self::toSecondPrecision($this->passwordChangedAt);
        if ($candidate <= $previous) {
            $candidate = $previous->modify('+1 second');
        }
        $this->passwordChangedAt = $candidate;
        $this->touch();
    }

    private static function toSecondPrecision(\DateTimeImmutable $value): \DateTimeImmutable
    {
        $normalized = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value->format('Y-m-d H:i:s'), $value->getTimezone());

        return false !== $normalized ? $normalized : $value->setTime(
            (int) $value->format('H'),
            (int) $value->format('i'),
            (int) $value->format('s'),
        );
    }

    /**
     * M33 KVKK: removes everything that identifies the person. The row stays so results and
     * audit references keep pointing at a (now anonymous) account; it can never sign in again.
     *
     * @internal prefer UserAnonymizer
     */
    public function anonymize(string $placeholderEmail, string $unusableHashedPassword, \DateTimeImmutable $now): void
    {
        $this->email = $placeholderEmail;
        $this->normalizedEmail = $placeholderEmail;
        $this->firstName = 'Silinmiş';
        $this->lastName = 'kullanıcı';
        $this->phone = null;
        $this->normalizedPhone = null;
        $this->phoneVerifiedAt = null;
        $this->username = null;
        $this->memberCode = null;
        $this->password = $unusableHashedPassword;
        $this->globalRoles = [];
        if (UserStatus::Archived !== $this->status) {
            $this->transitionTo(UserStatus::Archived);
        }
        $this->touch();
    }

    public function eraseCredentials(): void
    {
        // No transient plain-text credentials are stored on the entity.
    }

    /**
     * Invalidates other sessions after password, role, or status changes without custom serialization.
     */
    public function isEqualTo(UserInterface $user): bool
    {
        if (!$user instanceof self) {
            return false;
        }

        return $this->password === $user->password
            && $this->normalizedEmail === $user->normalizedEmail
            && $this->status === $user->status
            && $this->getRoles() === $user->getRoles();
    }

    public function __toString(): string
    {
        return $this->normalizedEmail;
    }

    #[ORM\PreUpdate]
    public function onPreUpdate(): void
    {
        $this->touch();
    }

    private function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable('now');
    }
}
