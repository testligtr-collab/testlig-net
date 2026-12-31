<?php

declare(strict_types=1);

namespace App\Backup;

/**
 * Picks where backups go: R2 when it is set up (project owner's choice, 31.12.2026), otherwise
 * Bunny, otherwise nowhere (the backup then stays on the server only and the command reports it).
 */
class OffsiteBackupStoreSelector
{
    public function __construct(
        private readonly R2BackupStore $r2,
        private readonly BunnyBackupStore $bunny,
    ) {
    }

    public function select(): ?OffsiteBackupStore
    {
        foreach ([$this->r2, $this->bunny] as $store) {
            if ($store->isReady()) {
                return $store;
            }
        }

        return null;
    }
}
