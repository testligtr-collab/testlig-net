<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\DocumentLibraryItem;
use App\Entity\Institution;
use App\Entity\Subject;
use App\Entity\User;
use App\Enum\CatalogPublicationStatus;
use App\Enum\DocumentLibraryStatus;
use App\Enum\GradeLevel;
use App\Enum\InstitutionStatus;
use App\LearningContent\Document\PdfDocumentInspector;
use App\Repository\CatalogTopicRepository;
use App\Repository\DocumentLibraryItemRepository;
use App\Repository\InstitutionMembershipRepository;
use App\Repository\SubjectRepository;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class DocumentLibraryQuery
{
    public function __construct(
        private readonly DocumentLibraryItemRepository $items,
        private readonly DocumentLibraryManager $library,
        private readonly InstitutionMembershipRepository $memberships,
        private readonly SubjectRepository $subjects,
        private readonly CatalogTopicRepository $topics,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    /**
     * @return array{
     *     subjects: list<array{id: string, name: string}>,
     *     grades: list<array{value: int, label: string}>,
     *     topics: list<array{id: string, label: string, subject_id: string, grade: int}>
     * }
     */
    public function formChoices(): array
    {
        $subjects = [];
        foreach ($this->subjects->findActiveOrdered() as $subject) {
            $subjects[] = ['id' => $subject->getId()->toRfc4122(), 'name' => $subject->getName()];
        }
        $grades = [];
        foreach (GradeLevel::cases() as $grade) {
            $grades[] = ['value' => $grade->value, 'label' => $grade->value.'. sınıf'];
        }
        $topics = [];
        foreach ($this->subjects->findActiveOrdered() as $subject) {
            foreach ($this->topics->findBindableForCanonicalSubject($subject) as $topic) {
                $unit = $topic->getUnit();
                $catalogSubject = $unit->getSubject();
                if (CatalogPublicationStatus::Published !== $topic->getStatus()
                    || CatalogPublicationStatus::Published !== $unit->getStatus()
                    || CatalogPublicationStatus::Published !== $catalogSubject->getStatus()
                ) {
                    continue;
                }
                $canonical = $catalogSubject->getCanonicalSubject();
                if (!$canonical instanceof Subject) {
                    continue;
                }
                $topics[] = [
                    'id' => $topic->getId()->toRfc4122(),
                    'label' => $catalogSubject->getGradeLevel()->value.'. sınıf · '.$catalogSubject->getName().' · '.$topic->getName(),
                    'subject_id' => $canonical->getId()->toRfc4122(),
                    'grade' => $catalogSubject->getGradeLevel()->value,
                ];
            }
        }

        return ['subjects' => $subjects, 'grades' => $grades, 'topics' => $topics];
    }

    /**
     * @return list<array{reference: string, title: string, subject: string, grade: int, topic: string, status: string, pdf_status: string, institution: string}>
     */
    public function teacherRows(User $actor, ?string $subjectId, ?int $grade, ?string $topicId): array
    {
        $rows = [];
        foreach ($this->items->findOwnedBy($actor) as $item) {
            if (!$this->matchesFilters($item, $subjectId, $grade, $topicId)) {
                continue;
            }
            $rows[] = $this->teacherRow($item);
        }

        return $rows;
    }

    /**
     * @return list<array{reference: string, title: string, subject: string, grade: int, topic: string, status: string, pdf_status: string, author: string, can_approve_pdf: bool, can_publish: bool, preview: string}>
     */
    public function adminRows(User $actor, ?string $subjectId, ?int $grade, ?string $topicId, ?DocumentLibraryStatus $status): array
    {
        $rows = [];
        foreach ($this->items->findForAdmin($status) as $item) {
            if (!$this->matchesFilters($item, $subjectId, $grade, $topicId)) {
                continue;
            }
            $reference = $this->library->reference($item);
            $ready = $item->getDocumentAsset()->isServable();
            $rows[] = [
                'reference' => $reference,
                'title' => $item->getTitle(),
                'subject' => $item->getSubject()->getName(),
                'grade' => $item->getGradeLevel()->value,
                'topic' => $item->getCatalogTopic()->getName(),
                'status' => DocumentLibraryStatus::Published === $item->getStatus() ? 'Yayında' : 'İncelemede',
                'pdf_status' => $ready ? 'Kullanıma hazır' : 'Onay bekliyor',
                'author' => trim($item->getCreatedBy()->getFirstName().' '.$item->getCreatedBy()->getLastName()),
                'can_approve_pdf' => !$ready && DocumentLibraryStatus::InReview === $item->getStatus(),
                'can_publish' => $ready && DocumentLibraryStatus::InReview === $item->getStatus() && !$item->getCreatedBy()->getId()->equals($actor->getId()),
                'preview' => $this->urls->generate('app_admin_document_library_preview', ['reference' => $reference]),
            ];
        }

        return $rows;
    }

    /**
     * @return list<array{type: string, title: string, description: string, subject: string, topic: string, lesson: string, open: string, topic_url: string, meta: string, subject_slug: string}>
     */
    public function studentItems(User $student, GradeLevel $grade, ?string $subjectSlug): array
    {
        $items = [];
        foreach ($this->items->findPublishedByGrade($grade) as $item) {
            if (!$this->visibleToStudent($item, $student, $grade)) {
                continue;
            }
            $catalogSubject = $item->getCatalogTopic()->getUnit()->getSubject();
            if (null !== $subjectSlug && $subjectSlug !== $catalogSubject->getSlug()) {
                continue;
            }
            $topic = $item->getCatalogTopic();
            $unit = $topic->getUnit();
            $reference = $this->library->reference($item);
            $asset = $item->getDocumentAsset();
            $items[] = [
                'type' => 'dokuman',
                'title' => $item->getTitle(),
                'description' => '',
                'subject' => $catalogSubject->getName(),
                'topic' => $topic->getName(),
                'lesson' => 'Kütüphane',
                'open' => $this->urls->generate('app_student_library_document', ['reference' => $reference]),
                'topic_url' => $this->urls->generate('app_student_course_topic', [
                    'subjectSlug' => $catalogSubject->getSlug(),
                    'unitSlug' => $unit->getSlug(),
                    'topicSlug' => $topic->getSlug(),
                ]),
                'meta' => trim($asset->getOriginalName().' · '.PdfDocumentInspector::sizeLabel($asset->getByteSize()), ' ·'),
                'subject_slug' => $catalogSubject->getSlug(),
            ];
        }

        return $items;
    }

    public function servableForStudent(User $student, GradeLevel $grade, string $reference): ?DocumentLibraryItem
    {
        $item = $this->library->findByReference($reference);
        if (!$item instanceof DocumentLibraryItem || !$this->visibleToStudent($item, $student, $grade)) {
            return null;
        }

        return $item;
    }

    private function visibleToStudent(DocumentLibraryItem $item, User $student, GradeLevel $grade): bool
    {
        if (!$item->isPublished() || $item->getGradeLevel() !== $grade || !$item->getDocumentAsset()->isServable()) {
            return false;
        }
        $topic = $item->getCatalogTopic();
        $unit = $topic->getUnit();
        $subject = $unit->getSubject();
        if (CatalogPublicationStatus::Published !== $topic->getStatus()
            || CatalogPublicationStatus::Published !== $unit->getStatus()
            || CatalogPublicationStatus::Published !== $subject->getStatus()
            || $subject->getGradeLevel() !== $grade
        ) {
            return false;
        }
        $institution = $item->getInstitution();
        if (!$institution instanceof Institution) {
            return true;
        }
        if (InstitutionStatus::Active !== $institution->getStatus()) {
            return false;
        }

        return $this->memberships->hasActiveMembership($student, $institution);
    }

    /**
     * @return array{reference: string, title: string, subject: string, grade: int, topic: string, status: string, pdf_status: string, institution: string}
     */
    private function teacherRow(DocumentLibraryItem $item): array
    {
        $institution = $item->getInstitution();

        return [
            'reference' => $this->library->reference($item),
            'title' => $item->getTitle(),
            'subject' => $item->getSubject()->getName(),
            'grade' => $item->getGradeLevel()->value,
            'topic' => $item->getCatalogTopic()->getName(),
            'status' => DocumentLibraryStatus::Published === $item->getStatus() ? 'Yayında' : 'İncelemede',
            'pdf_status' => $item->getDocumentAsset()->isServable() ? 'Kullanıma hazır' : 'Onay bekliyor',
            'institution' => $institution instanceof Institution ? $institution->getName() : 'Platform',
        ];
    }

    private function matchesFilters(DocumentLibraryItem $item, ?string $subjectId, ?int $grade, ?string $topicId): bool
    {
        if (null !== $subjectId && '' !== $subjectId && $item->getSubject()->getId()->toRfc4122() !== $subjectId) {
            return false;
        }
        if (null !== $grade && $item->getGradeLevel()->value !== $grade) {
            return false;
        }
        if (null !== $topicId && '' !== $topicId && $item->getCatalogTopic()->getId()->toRfc4122() !== $topicId) {
            return false;
        }

        return true;
    }
}
