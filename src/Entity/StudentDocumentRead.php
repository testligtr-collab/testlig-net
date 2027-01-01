<?php

declare(strict_types=1);

namespace App\Entity;

use App\Time\UtcInstant;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Parent follow-up (Hüseyin, 30.12.2026): a student opened ("okudu") or downloaded ("indirdi")
 * a topic PDF. One row per student and document; the parent summary counts these.
 */
#[ORM\Entity]
#[ORM\Table(name: 'student_document_reads')]
#[ORM\Index(name: 'idx_student_document_reads_user_opened', columns: ['user_id', 'last_opened_at'])]
class StudentDocumentRead
{
    #[ORM\Id]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Id]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'asset_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private LearningDocumentAsset $asset;

    #[ORM\Column(name: 'first_opened_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $firstOpenedAt;

    #[ORM\Column(name: 'last_opened_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $lastOpenedAt;

    #[ORM\Column(name: 'open_count', type: Types::INTEGER, options: ['unsigned' => true])]
    private int $openCount = 1;

    #[ORM\Column(name: 'downloaded_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $downloadedAt = null;

    public function __construct(User $user, LearningDocumentAsset $asset, \DateTimeImmutable $now)
    {
        $this->user = $user;
        $this->asset = $asset;
        $this->firstOpenedAt = UtcInstant::ensure($now);
        $this->lastOpenedAt = $this->firstOpenedAt;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getAsset(): LearningDocumentAsset
    {
        return $this->asset;
    }

    public function getFirstOpenedAt(): \DateTimeImmutable
    {
        return $this->firstOpenedAt;
    }

    public function getLastOpenedAt(): \DateTimeImmutable
    {
        return $this->lastOpenedAt;
    }

    public function getOpenCount(): int
    {
        return $this->openCount;
    }

    public function getDownloadedAt(): ?\DateTimeImmutable
    {
        return $this->downloadedAt;
    }
}
