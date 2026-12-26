<?php

declare(strict_types=1);

namespace App\Entity;

use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The Google account (OpenID "sub") that signed in to a Testlig account. Set on the first Google
 * sign-in; afterwards another Google account with the same e-mail cannot take it over.
 */
#[ORM\Entity]
#[ORM\Table(name: 'user_google_identities')]
#[ORM\UniqueConstraint(name: 'uniq_user_google_sub', columns: ['google_sub'])]
class UserGoogleIdentity
{
    #[ORM\Id]
    #[ORM\OneToOne]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(name: 'google_sub', length: 64)]
    private string $googleSub;

    #[ORM\Column(name: 'linked_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $linkedAt;

    #[ORM\Column(name: 'last_login_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $lastLoginAt;

    public function __construct(User $user, string $googleSub, \DateTimeImmutable $now)
    {
        $this->user = $user;
        $this->googleSub = $googleSub;
        $this->linkedAt = UtcInstant::ensure($now);
        $this->lastLoginAt = UtcInstant::ensure($now);
    }

    public function touch(\DateTimeImmutable $now): void
    {
        $this->lastLoginAt = UtcInstant::ensure($now);
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getGoogleSub(): string
    {
        return $this->googleSub;
    }
}
