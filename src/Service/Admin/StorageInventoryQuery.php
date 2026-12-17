<?php

declare(strict_types=1);

namespace App\Service\Admin;

use Doctrine\DBAL\Connection;

/**
 * One grouped count of stored files by kind. Paths and storage keys are not selected.
 */
final class StorageInventoryQuery
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /**
     * @return list<array{kind: string, label: string, count: int, bytes: int|null, size: string|null, note: string|null}>
     */
    public function rows(): array
    {
        $sql = <<<'SQL'
            SELECT kind, COUNT(*) AS file_count, COALESCE(SUM(byte_size), 0) AS total_bytes
            FROM (
                SELECT 'pdf' AS kind, byte_size FROM learning_document_assets
                UNION ALL
                SELECT kind, byte_size FROM stored_media_assets
                UNION ALL
                SELECT 'homework_pdf' AS kind, byte_size FROM homework_submission_attachments
            ) stored_files
            GROUP BY kind
            SQL;

        /** @var list<array{kind: mixed, file_count: mixed, total_bytes: mixed}> $grouped */
        $grouped = $this->connection->fetchAllAssociative($sql);
        $byKind = [];
        foreach ($grouped as $row) {
            if (!\is_string($row['kind'] ?? null)) {
                continue;
            }
            $byKind[$row['kind']] = [
                'count' => (int) $row['file_count'],
                'bytes' => (int) $row['total_bytes'],
            ];
        }

        $labels = [
            'pdf' => 'PDF dokümanlar',
            'image' => 'Soru görselleri',
            'homework_pdf' => 'Ödev PDF dosyaları',
            'document' => 'Diğer belgeler',
            'video' => 'Kayıtlı videolar',
            'audio' => 'Ses dosyaları',
            'thumbnail' => 'Küçük görseller',
        ];

        $rows = [];
        foreach ($labels as $kind => $label) {
            $count = $byKind[$kind]['count'] ?? 0;
            $bytes = $byKind[$kind]['bytes'] ?? 0;
            unset($byKind[$kind]);
            $rows[] = [
                'kind' => $kind,
                'label' => $label,
                'count' => $count,
                'bytes' => 0 === $count ? null : $bytes,
                'size' => 0 === $count ? null : $this->sizeLabel($bytes),
                'note' => null,
            ];
        }
        foreach ($byKind as $kind => $stats) {
            $rows[] = [
                'kind' => $kind,
                'label' => 'Diğer dosyalar',
                'count' => $stats['count'],
                'bytes' => 0 === $stats['count'] ? null : $stats['bytes'],
                'size' => 0 === $stats['count'] ? null : $this->sizeLabel($stats['bytes']),
                'note' => null,
            ];
        }
        $rows[] = [
            'kind' => 'linked_video',
            'label' => 'Videolar',
            'count' => 0,
            'bytes' => null,
            'size' => null,
            'note' => 'Bağlantı (YouTube/Vimeo)',
        ];

        return $rows;
    }

    private function sizeLabel(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes.' B';
        }
        if ($bytes < 1024 * 1024) {
            return str_replace('.', ',', (string) round($bytes / 1024, 1)).' KB';
        }

        return str_replace('.', ',', (string) round($bytes / (1024 * 1024), 1)).' MB';
    }
}
