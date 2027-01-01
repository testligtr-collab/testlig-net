<?php

declare(strict_types=1);

namespace App\Learning;

use App\Entity\LearningDocumentAsset;
use App\Entity\User;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Parent follow-up: records that a student opened or downloaded a topic PDF and counts them.
 * Demo accounts (role preview) are never recorded.
 */
final class StudentDocumentReadTracker
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
    }

    public function record(User $student, LearningDocumentAsset $asset, bool $download): void
    {
        if ($student->isDemo()) {
            return;
        }
        $now = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $downloadedAt = $download ? $now : null;
        $this->entityManager->getConnection()->executeStatement(
            'INSERT INTO student_document_reads (user_id, asset_id, first_opened_at, last_opened_at, open_count, downloaded_at)
             VALUES (?, ?, ?, ?, 1, ?)
             ON DUPLICATE KEY UPDATE last_opened_at = VALUES(last_opened_at), open_count = open_count + 1,
                downloaded_at = COALESCE(downloaded_at, VALUES(downloaded_at))',
            [$student->getId()->toBinary(), $asset->getId()->toBinary(), $now, $now, $downloadedAt],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::STRING, ParameterType::STRING, null === $downloadedAt ? ParameterType::NULL : ParameterType::STRING],
        );
    }

    /**
     * @return array{opened: int, downloaded: int}
     */
    public function counts(User $student, ?\DateTimeImmutable $since = null): array
    {
        $sql = 'SELECT COUNT(*) AS opened, COALESCE(SUM(downloaded_at IS NOT NULL), 0) AS downloaded FROM student_document_reads WHERE user_id = ?';
        $params = [$student->getId()->toBinary()];
        $types = [ParameterType::BINARY];
        if ($since instanceof \DateTimeImmutable) {
            $sql .= ' AND last_opened_at >= ?';
            $params[] = $since->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $types[] = ParameterType::STRING;
        }
        $row = $this->entityManager->getConnection()->fetchAssociative($sql, $params, $types);

        return [
            'opened' => (int) ($row['opened'] ?? 0),
            'downloaded' => (int) ($row['downloaded'] ?? 0),
        ];
    }
}
