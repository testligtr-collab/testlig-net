<?php

declare(strict_types=1);

namespace App\Backup;

/**
 * Where nightly database backups go besides the server (Bunny or Cloudflare R2).
 */
interface OffsiteBackupStore
{
    /** Short name for logs: "bunny" or "r2". */
    public function label(): string;

    public function isReady(): bool;

    /**
     * @throws \RuntimeException
     */
    public function upload(string $path, string $name): void;

    /**
     * Returns false when that day has no backup.
     *
     * @throws \RuntimeException on transport errors
     */
    public function download(string $name, string $path): bool;

    /**
     * @param list<\DateTimeImmutable> $days
     */
    public function deleteDays(array $days): int;
}
