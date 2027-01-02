<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\SecurityAuditContext;
use App\Entity\CatalogTopic;
use App\Entity\DocumentLibraryItem;
use App\Entity\Institution;
use App\Entity\LearningDocumentAsset;
use App\Entity\Subject;
use App\Entity\User;
use App\Enum\CatalogPublicationStatus;
use App\Enum\DocumentLibraryStatus;
use App\Enum\GradeLevel;
use App\Enum\InstitutionMembershipRole;
use App\Enum\InstitutionMembershipStatus;
use App\Enum\InstitutionStatus;
use App\Enum\LearningDocumentStatus;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Enum\SubjectStatus;
use App\Enum\UserRole;
use App\Exception\DocumentLibraryException;
use App\Exception\LearningContentException;
use App\Homework\Pdf\HomeworkPdfScanException;
use App\Homework\Pdf\HomeworkPdfUploadGate;
use App\Repository\CatalogTopicRepository;
use App\Repository\DocumentLibraryItemRepository;
use App\Repository\InstitutionMembershipRepository;
use App\Repository\SubjectRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Uid\Uuid;

/**
 * Teacher PDF library: gated upload, admin review, publish. Does not pretend a scan ran.
 */
final class DocumentLibraryManager
{
    public function __construct(
        private readonly DocumentLibraryItemRepository $items,
        private readonly SubjectRepository $subjects,
        private readonly CatalogTopicRepository $topics,
        private readonly InstitutionMembershipRepository $memberships,
        private readonly LearningDocumentManager $documents,
        private readonly HomeworkPdfUploadGate $uploadGate,
        private readonly ActiveVerifiedUserPolicy $activeUsers,
        private readonly SecurityAuditRecorder $audit,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
        private readonly InvitationCodeDigestHasher $references,
    ) {
    }

    public function mayUpload(): bool
    {
        return $this->uploadGate->mayAcceptUpload();
    }

    public function canUseTeacherLibrary(User $actor): bool
    {
        if (!$this->activeUsers->isActiveAndVerified($actor)) {
            return false;
        }
        if ($this->holdsTeacherRole($actor)) {
            return true;
        }

        return [] !== $this->teacherInstitutions($actor);
    }

    public function canReview(User $actor): bool
    {
        if (!$this->activeUsers->isActiveAndVerified($actor)) {
            return false;
        }
        $roles = $actor->getRoles();

        return \in_array(UserRole::SuperAdmin->value, $roles, true)
            || \in_array(UserRole::Admin->value, $roles, true);
    }

    /**
     * @return list<Institution>
     */
    public function teacherInstitutions(User $actor): array
    {
        $institutions = [];
        foreach ($this->memberships->createQueryBuilder('m')
            ->addSelect('i')
            ->innerJoin('m.institution', 'i')
            ->andWhere('m.user = :user')
            ->andWhere('m.role = :role')
            ->andWhere('m.status = :membership')
            ->andWhere('i.status = :institution')
            ->setParameter('user', $actor->getId(), 'uuid')
            ->setParameter('role', InstitutionMembershipRole::Teacher)
            ->setParameter('membership', InstitutionMembershipStatus::Active)
            ->setParameter('institution', InstitutionStatus::Active)
            ->orderBy('i.name', 'ASC')
            ->getQuery()
            ->getResult() as $membership) {
            $institutions[] = $membership->getInstitution();
        }

        return $institutions;
    }

    public function submit(
        User $actor,
        string $title,
        string $subjectId,
        int $grade,
        string $topicId,
        ?string $institutionId,
        UploadedFile $file,
    ): DocumentLibraryItem {
        if (!$this->canUseTeacherLibrary($actor)) {
            throw DocumentLibraryException::notFound();
        }
        try {
            $this->uploadGate->assertMayAcceptUpload();
        } catch (HomeworkPdfScanException) {
            throw DocumentLibraryException::invalid('Doküman yükleme şu an kapalı; güvenlik taraması hazır olunca açılacak.');
        }

        $gradeLevel = GradeLevel::tryFrom($grade);
        if (!$gradeLevel instanceof GradeLevel) {
            throw DocumentLibraryException::invalid('Sınıf seçin.');
        }
        if (!Uuid::isValid($subjectId) || !Uuid::isValid($topicId)) {
            throw DocumentLibraryException::invalid('Ders ve konu seçin.');
        }
        $subject = $this->subjects->find(Uuid::fromString($subjectId));
        if (!$subject instanceof Subject || SubjectStatus::Active !== $subject->getStatus()) {
            throw DocumentLibraryException::invalid('Ders seçin.');
        }
        $topic = $this->topics->findOneById(Uuid::fromString($topicId));
        if (!$topic instanceof CatalogTopic) {
            throw DocumentLibraryException::invalid('Konu seçin.');
        }
        $this->assertTopicMatches($topic, $subject, $gradeLevel);

        $institution = $this->resolveInstitution($actor, $institutionId);

        try {
            $asset = $this->documents->receive($actor, $file);
        } catch (LearningContentException $exception) {
            throw DocumentLibraryException::invalid($exception->getMessage());
        }

        $item = DocumentLibraryItem::submit(
            $actor,
            $institution,
            $subject,
            $gradeLevel,
            $topic,
            $asset,
            $title,
            \DateTimeImmutable::createFromInterface($this->clock->now()),
        );
        $this->items->save($item);
        $this->audit->record(new SecurityAuditContext(
            action: SecurityAuditAction::DocumentLibrarySubmitted,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $actor,
            metadata: [
                'document_library_item_id' => $item->getId()->toRfc4122(),
                'subject_id' => $subject->getId()->toRfc4122(),
                'grade_level' => $gradeLevel->value,
                'catalog_topic_id' => $topic->getId()->toRfc4122(),
                'institution_id' => $institution?->getId()->toRfc4122(),
                'asset_id' => $asset->getId()->toRfc4122(),
                'status' => $item->getStatus()->value,
            ],
            correlationId: Uuid::v7()->toRfc4122(),
            captureRequestHashes: false,
        ), true);

        return $item;
    }

    public function approvePdf(User $actor, string $reference): void
    {
        $item = $this->requireReviewItem($actor, $reference);
        try {
            $this->documents->markReady($actor, $this->documents->publicHandle($item->getDocumentAsset()->getId()));
        } catch (LearningContentException $exception) {
            throw DocumentLibraryException::invalid($exception->getMessage());
        }
    }

    public function publish(User $actor, string $reference): void
    {
        $item = $this->requireReviewItem($actor, $reference);
        if ($item->getCreatedBy()->getId()->equals($actor->getId()) && !$this->activeUsers->isActiveVerifiedSuperAdmin($actor)) {
            throw DocumentLibraryException::invalid('Yükleyen kişi kendi dokümanını yayımlayamaz.');
        }
        if (!$item->getDocumentAsset()->isServable()) {
            throw DocumentLibraryException::invalid('Önce PDF onaylanmalıdır.');
        }
        $item->publish($actor, \DateTimeImmutable::createFromInterface($this->clock->now()));
        $this->entityManager->flush();
        $this->audit->record(new SecurityAuditContext(
            action: SecurityAuditAction::DocumentLibraryPublished,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $actor,
            metadata: [
                'document_library_item_id' => $item->getId()->toRfc4122(),
                'status' => DocumentLibraryStatus::Published->value,
                'asset_id' => $item->getDocumentAsset()->getId()->toRfc4122(),
            ],
            correlationId: Uuid::v7()->toRfc4122(),
            captureRequestHashes: false,
        ), true);
    }

    public function requireReviewItem(User $actor, string $reference): DocumentLibraryItem
    {
        if (!$this->canReview($actor)) {
            throw DocumentLibraryException::notFound();
        }
        $item = $this->findByReference($reference);
        if (!$item instanceof DocumentLibraryItem) {
            throw DocumentLibraryException::notFound();
        }

        return $item;
    }

    public function requireOwned(User $actor, string $reference): DocumentLibraryItem
    {
        if (!$this->canUseTeacherLibrary($actor)) {
            throw DocumentLibraryException::notFound();
        }
        $item = $this->findByReference($reference);
        if (!$item instanceof DocumentLibraryItem || !$item->getCreatedBy()->getId()->equals($actor->getId())) {
            throw DocumentLibraryException::notFound();
        }

        return $item;
    }

    public function readableAsset(User $actor, DocumentLibraryItem $item): LearningDocumentAsset
    {
        $asset = $item->getDocumentAsset();
        if ($this->canReview($actor)) {
            try {
                return $this->documents->requireReadable($actor, $this->documents->publicHandle($asset->getId()));
            } catch (LearningContentException) {
                throw DocumentLibraryException::notFound();
            }
        }
        if ($item->getCreatedBy()->getId()->equals($actor->getId())
            && \in_array($asset->getStatus(), [LearningDocumentStatus::Pending, LearningDocumentStatus::Ready], true)
        ) {
            try {
                return $this->documents->requireReadable($actor, $this->documents->publicHandle($asset->getId()));
            } catch (LearningContentException) {
                throw DocumentLibraryException::notFound();
            }
        }

        throw DocumentLibraryException::notFound();
    }

    public function reference(DocumentLibraryItem $item): string
    {
        return $this->references->workspaceReference('document_library', $item->getId());
    }

    public function findByReference(string $reference): ?DocumentLibraryItem
    {
        if (1 !== preg_match('/^[0-9a-f]{20}$/', $reference)) {
            return null;
        }
        foreach ($this->items->findForAdmin(null) as $item) {
            if (hash_equals($this->reference($item), $reference)) {
                return $item;
            }
        }

        return null;
    }

    private function resolveInstitution(User $actor, ?string $institutionId): ?Institution
    {
        $institutions = $this->teacherInstitutions($actor);
        if ([] === $institutions) {
            if (!$this->holdsTeacherRole($actor)) {
                throw DocumentLibraryException::notFound();
            }

            return null;
        }
        if (1 === \count($institutions) && (null === $institutionId || '' === $institutionId)) {
            return $institutions[0];
        }
        if (null === $institutionId || !Uuid::isValid($institutionId)) {
            throw DocumentLibraryException::invalid('Kurum seçin.');
        }
        $wanted = Uuid::fromString($institutionId);
        foreach ($institutions as $institution) {
            if ($institution->getId()->equals($wanted)) {
                return $institution;
            }
        }

        throw DocumentLibraryException::notFound();
    }

    private function assertTopicMatches(CatalogTopic $topic, Subject $subject, GradeLevel $grade): void
    {
        $unit = $topic->getUnit();
        $catalogSubject = $unit->getSubject();
        $canonical = $catalogSubject->getCanonicalSubject();
        if (CatalogPublicationStatus::Published !== $topic->getStatus()
            || CatalogPublicationStatus::Published !== $unit->getStatus()
            || CatalogPublicationStatus::Published !== $catalogSubject->getStatus()
            || $catalogSubject->getGradeLevel() !== $grade
            || !$canonical instanceof Subject
            || !$canonical->getId()->equals($subject->getId())
        ) {
            throw DocumentLibraryException::invalid('Konu, seçilen ders ve sınıfla eşleşmiyor.');
        }
    }

    private function holdsTeacherRole(User $actor): bool
    {
        $roles = $actor->getRoles();

        return \in_array(UserRole::Teacher->value, $roles, true)
            || \in_array(UserRole::ExpertTeacher->value, $roles, true)
            || \in_array(UserRole::HeadTeacher->value, $roles, true);
    }
}
