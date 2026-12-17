<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Last SuperAdmin connection-test result for one upload provider.
 * The row stores only success and time. Secrets stay in the environment.
 */
#[ORM\Entity]
#[ORM\Table(name: 'storage_connection_probes')]
class StorageConnectionProbe
{
    #[ORM\Id]
    #[ORM\Column(length: 16)]
    private string $provider;

    #[ORM\Column]
    private bool $succeeded;

    #[ORM\Column(name: 'tested_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $testedAt;

    public function __construct(string $provider, bool $succeeded, \DateTimeImmutable $testedAt)
    {
        $this->provider = $provider;
        $this->succeeded = $succeeded;
        $this->testedAt = $testedAt;
    }

    public function provider(): string
    {
        return $this->provider;
    }

    public function succeeded(): bool
    {
        return $this->succeeded;
    }

    public function testedAt(): \DateTimeImmutable
    {
        return $this->testedAt;
    }
}
