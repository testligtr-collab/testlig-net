<?php

declare(strict_types=1);

namespace App\Backup;

use App\PlatformSettings\UploadStorageProviderChoice;

/**
 * Picks where backups go: the admin's choice when set; otherwise R2 when it is set up (project
 * owner's choice, 31.12.2026), otherwise Bunny, otherwise nowhere (the backup then stays on the server only and the command reports it).
 */
class OffsiteBackupStoreSelector
{
    public function __construct(
        private readonly R2BackupStore $r2,
        private readonly BunnyBackupStore $bunny,
        private readonly ?UploadStorageProviderChoice $choice = null,
    ) {
    }

    public function select(): ?OffsiteBackupStore
    {
        // Yönetim › Platform ayarları › Depolama › Veritabanı yedekleri (31.12.2026).
        $chosen = $this->choice?->forBackups();
        if ('local' === $chosen) {
            return null;
        }
        if ('r2' === $chosen || 'bunny' === $chosen) {
            $store = 'r2' === $chosen ? $this->r2 : $this->bunny;

            return $store->isReady() ? $store : null;
        }
        foreach ([$this->r2, $this->bunny] as $store) {
            if ($store->isReady()) {
                return $store;
            }
        }

        return null;
    }
}
