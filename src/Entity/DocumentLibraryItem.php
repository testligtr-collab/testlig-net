<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\DocumentLibraryStatus;
use App\Enum\GradeLevel;
use App\Exception\DocumentLibraryException;
use App\Repository\DocumentLibraryItemRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * Independent PDF library row. Bytes stay on LearningDocumentAsset.
 */
#[ORM\Entity(repositoryClass: DocumentLibraryItemRepository::class)]
#[ORM\Table(name: 'document_library_items')]
#[ORM\UniqueConstraint(name: 'uniq_dli_document_asset', columns: ['document_asset_id'])]
#[ORM\Index(name: 'idx_dli_status_created', columns: ['status', 'created_at'])]
#[ORM\Index(name: 'idx_dli_created_by', columns: ['created_by_id'])]
#[ORM\Index(name: 'idx_dli_institution', columns: ['institution_id'])]
#[ORM\Index(name: 'idx_dli_subject_grade', columns: ['subject_id', 'grade_level'])]
#[ORM\Index(name: 'idx_dli_topic', columns: ['catalog_topic_id'])]
#[ORM\Index(name: 'idx_dli_published_by', columns: ['published_by_id'])]
class DocumentLibraryItem
{
    public const TITLE_MIN = 2;
    public const TITLE_MAX = 180;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'created_by_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private User $createdBy;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'institution_id', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
    private ?Institution $institution;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'subject_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private Subject $subject;

    #[ORM\Column(name: 'grade_level', enumType: GradeLevel::class)]
    private GradeLevel $gradeLevel;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'catalog_topic_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private CatalogTopic $catalogTopic;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'document_asset_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private LearningDocumentAsset $documentAsset;

    #[ORM\Column(length: self::TITLE_MAX)]
    private string $title;

    #[ORM\Column(length: 16, enumType: DocumentLibraryStatus::class)]
    private DocumentLibraryStatus $status;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'published_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $publishedAt;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'published_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $publishedBy;

    private function __construct(
        User $createdBy,
        ?Institution $institution,
        Subject $subject,
        GradeLevel $gradeLevel,
        CatalogTopic $catalogTopic,
        LearningDocumentAsset $documentAsset,
        string $title,
        \DateTimeImmutable $now,
    ) {
        $this->id = new UuidV7();
        $this->createdBy = $createdBy;
        $this->institution = $institution;
        $this->subject = $subject;
        $this->gradeLevel = $gradeLevel;
        $this->catalogTopic = $catalogTopic;
        $this->documentAsset = $documentAsset;
        $this->title = $title;
        $this->status = DocumentLibraryStatus::InReview;
        $this->createdAt = $now;
        $this->publishedAt = null;
        $this->publishedBy = null;
    }

    public static function submit(
        User $createdBy,
        ?Institution $institution,
        Subject $subject,
        GradeLevel $gradeLevel,
        CatalogTopic $catalogTopic,
        LearningDocumentAsset $documentAsset,
        string $title,
        \DateTimeImmutable $now,
    ): self {
        $title = trim($title);
        $length = mb_strlen($title);
        if ($length < self::TITLE_MIN || $length > self::TITLE_MAX) {
            throw DocumentLibraryException::invalid('Başlık 2 ile 180 karakter arasında olmalıdır.');
        }

        return new self($createdBy, $institution, $subject, $gradeLevel, $catalogTopic, $documentAsset, $title, $now);
    }

    public function publish(User $actor, \DateTimeImmutable $now): void
    {
        if (DocumentLibraryStatus::InReview !== $this->status) {
            throw DocumentLibraryException::invalid('Yalnız incelemedeki doküman yayımlanabilir.');
        }
        $this->status = DocumentLibraryStatus::Published;
        $this->publishedAt = $now;
        $this->publishedBy = $actor;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    #[Ignore]
    public function getCreatedBy(): User
    {
        return $this->createdBy;
    }

    #[Ignore]
    public function getInstitution(): ?Institution
    {
        return $this->institution;
    }

    public function getSubject(): Subject
    {
        return $this->subject;
    }

    public function getGradeLevel(): GradeLevel
    {
        return $this->gradeLevel;
    }

    public function getCatalogTopic(): CatalogTopic
    {
        return $this->catalogTopic;
    }

    #[Ignore]
    public function getDocumentAsset(): LearningDocumentAsset
    {
        return $this->documentAsset;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getStatus(): DocumentLibraryStatus
    {
        return $this->status;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getPublishedAt(): ?\DateTimeImmutable
    {
        return $this->publishedAt;
    }

    public function isPublished(): bool
    {
        return DocumentLibraryStatus::Published === $this->status;
    }
}
