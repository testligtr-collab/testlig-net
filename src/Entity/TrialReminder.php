<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * M01 deneme üyeliği: the "trial ends soon" e-mail is sent once per trial license.
 */
#[ORM\Entity]
#[ORM\Table(name: 'trial_reminders')]
class TrialReminder
{
    #[ORM\Id]
    #[ORM\OneToOne(targetEntity: AccessLicense::class)]
    #[ORM\JoinColumn(name: 'license_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private AccessLicense $license;

    #[ORM\Column(name: 'sent_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $sentAt;

    public function __construct(AccessLicense $license, \DateTimeImmutable $sentAt)
    {
        $this->license = $license;
        $this->sentAt = $sentAt;
    }

    public function getLicense(): AccessLicense
    {
        return $this->license;
    }

    public function getSentAt(): \DateTimeImmutable
    {
        return $this->sentAt;
    }
}
