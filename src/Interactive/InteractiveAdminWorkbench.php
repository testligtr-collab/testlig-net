<?php

declare(strict_types=1);

namespace App\Interactive;

use App\Entity\CurriculumLearningOutcome;
use App\Entity\LearningContent;
use App\Entity\LearningContentRevision;
use App\Entity\User;
use App\Enum\CurriculumContentStatus;
use App\Enum\CurriculumStatus;
use App\Enum\LearningContentScope;
use App\Enum\LearningContentStatus;
use App\Enum\LearningContentType;
use App\Enum\ResourceAccessClass;
use App\Enum\UserRole;
use App\Exception\AccessEntitlementException;
use App\Exception\LearningContentException;
use App\LearningContent\Content\LearningContentDocument;
use App\LearningContent\Content\LearningContentDocumentValidator;
use App\Presentation\AdminSimulationsDraftLabels;
use App\Repository\CurriculumLearningOutcomeRepository;
use App\Repository\LearningContentAccessPolicyRepository;
use App\Repository\LearningContentOutcomeAlignmentRepository;
use App\Repository\LearningContentRepository;
use App\Service\AccessPackageManager;
use App\Service\Admin\AdminPagination;
use App\Service\LearningContentManager;
use Symfony\Component\Uid\Uuid;

/**
 * SuperAdmin games/simulations list, JSON package edit, preview links and lifecycle.
 */
final class InteractiveAdminWorkbench
{
    public function __construct(
        private readonly LearningContentRepository $contents,
        private readonly LearningContentManager $manager,
        private readonly LearningContentDocumentValidator $validator,
        private readonly LearningContentAccessPolicyRepository $policies,
        private readonly AccessPackageManager $packages,
        private readonly CurriculumLearningOutcomeRepository $outcomes,
        private readonly LearningContentOutcomeAlignmentRepository $alignments,
        private readonly InteractiveOutcomeCatalog $outcomeCatalog,
    ) {
    }

    /**
     * @param array<string, mixed> $rawFilters query parameters (q, ders, sinif, durum)
     *
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, last_page: int, filters: array{q: string, subject: string, grade: int, status: string}, status_counts: array<string, int>, subjects: list<array{id: string, name: string}>}
     */
    public function list(LearningContentType $type, int $page, array $rawFilters = []): array
    {
        $filters = self::normalizeFilters($rawFilters);
        $total = $this->contents->countPlatformInteractiveForAdmin($type, $filters);
        $pageSize = AdminPagination::DEFAULT_PAGE_SIZE;
        $lastPage = max(1, intdiv(max(0, $total - 1), $pageSize) + 1);
        $page = min($lastPage, AdminPagination::normalizePage($page));
        $rows = [];
        foreach ($this->contents->listPlatformInteractiveForAdmin($type, AdminPagination::offset($page, $pageSize), $pageSize, $filters) as $content) {
            $rows[] = $this->row($content);
        }

        return [
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'last_page' => $lastPage,
            'filters' => $filters,
            'status_counts' => $this->contents->countPlatformInteractiveByStatusForAdmin($type, $filters),
            'subjects' => $this->contents->subjectsWithPlatformInteractive($type),
        ];
    }

    /**
     * @param array<string, mixed> $raw
     *
     * @return array{q: string, subject: string, grade: int, status: string}
     */
    public static function normalizeFilters(array $raw): array
    {
        $q = \is_string($raw['q'] ?? null) ? mb_substr(trim($raw['q']), 0, 80) : '';
        $subject = \is_string($raw['ders'] ?? null) && Uuid::isValid($raw['ders']) ? $raw['ders'] : '';
        $grade = is_numeric($raw['sinif'] ?? null) ? (int) $raw['sinif'] : 0;
        $grade = $grade >= 1 && $grade <= 12 ? $grade : 0;
        $status = \is_string($raw['durum'] ?? null) && \in_array($raw['durum'], ['draft', 'in_review', 'published'], true) ? $raw['durum'] : '';

        return ['q' => $q, 'subject' => $subject, 'grade' => $grade, 'status' => $status];
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(LearningContent $content): array
    {
        $row = $this->row($content);
        $revision = $content->getCurrentRevision();
        $document = $this->document($revision);
        $payload = null;
        if ($document instanceof LearningContentDocument && $document->isInteractive()) {
            $payload = LearningContentType::EducationalGame === $content->getContentType()
                ? ($document->interactivePayload ?? [])
                : $document->interactivePayload;
        }
        $row['payload_json'] = json_encode($payload, \JSON_UNESCAPED_UNICODE | \JSON_PRETTY_PRINT | \JSON_THROW_ON_ERROR);
        $row['engine'] = $document?->engine;
        $row['sealed'] = $revision instanceof LearningContentRevision && $revision->isSealed();
        $row['suggested_code'] = $this->outcomeCatalog->suggestedCode($content);
        $suggested = $this->publishedOutcome($content, $row['suggested_code']);
        $row['suggested_outcome_code'] = $suggested?->getCode();
        $row['outcome_choices'] = $this->publishedOutcomeChoices($content);
        $row['bound_codes'] = [];
        if ($revision instanceof LearningContentRevision) {
            foreach ($this->alignments->findByRevision($revision) as $alignment) {
                $row['bound_codes'][] = $alignment->getLearningOutcome()->getCode();
            }
        }

        return $row;
    }

    public function savePayload(LearningContent $content, User $actor, string $json): void
    {
        $revision = $content->getCurrentRevision();
        if (!$revision instanceof LearningContentRevision) {
            throw LearningContentException::notFound();
        }
        if ($revision->isSealed()) {
            throw LearningContentException::revisionSealed();
        }
        $document = $this->document($revision);
        if (!$document instanceof LearningContentDocument || !$document->isInteractive() || !\is_string($document->engine)) {
            throw LearningContentException::contentInvalid('Bu kayıt motorlu bir paket değil.');
        }
        try {
            $decoded = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw LearningContentException::contentInvalid('JSON geçersiz.');
        }
        if (LearningContentType::EducationalGame === $content->getContentType()) {
            if (!\is_array($decoded) || array_is_list($decoded)) {
                throw LearningContentException::contentInvalid('Oyun verisi bir JSON nesnesi olmalıdır.');
            }
            $next = LearningContentDocument::fromArray(['engine' => $document->engine, 'data' => $decoded]);
        } else {
            if (null !== $decoded && (!\is_array($decoded) || array_is_list($decoded))) {
                throw LearningContentException::contentInvalid('Simülasyon görevi bir JSON nesnesi veya boş olmalıdır.');
            }
            $next = LearningContentDocument::fromArray(['engine' => $document->engine, 'task' => $decoded]);
        }
        $this->validator->validate($next);
        $this->manager->updateUnsealedRevision(
            $revision,
            $actor,
            $next,
            'interactive_json_save',
            $revision->getEstimatedMinutes(),
            $revision->getLanguage(),
            $revision->getSourceType(),
            $revision->getSourceReference(),
            $revision->getAccessibilityMetadata(),
        );
    }

    public function cloneDraft(LearningContent $content, User $actor): void
    {
        if (LearningContentStatus::Published === $content->getStatus()) {
            $this->manager->returnToDraft($content, $actor, 'interactive_unpublish_for_clone');
            $fresh = $this->contents->findOneById($content->getId());
            if ($fresh instanceof LearningContent) {
                $content = $fresh;
            }
        }
        $this->manager->cloneAsNewRevision($content, $actor, 'interactive_revision_clone');
    }

    /**
     * Ids of the first records matching the list filters, in list order (for "apply to the filter" bulk actions).
     *
     * @param array<string, mixed> $rawFilters query parameters (q, ders, sinif, durum)
     *
     * @return list<string>
     */
    public function filteredIds(LearningContentType $type, array $rawFilters, int $limit = 100): array
    {
        $ids = [];
        foreach ($this->contents->listPlatformInteractiveForAdmin($type, 0, max(1, min(100, $limit)), self::normalizeFilters($rawFilters)) as $content) {
            $ids[] = $content->getId()->toRfc4122();
        }

        return $ids;
    }

    /**
     * Sends several drafts to review. Each item runs its own lifecycle checks; failures are counted, not hidden.
     *
     * @param list<string> $ids
     *
     * @return array{sent: int, skipped: int}
     */
    public function bulkSubmit(LearningContentType $type, array $ids, User $actor): array
    {
        $sent = 0;
        $skipped = 0;
        foreach (\array_slice(array_values(array_unique($ids)), 0, 100) as $id) {
            try {
                $content = $this->requireInteractive($id, $type);
                if (LearningContentStatus::Draft !== $content->getStatus()) {
                    ++$skipped;
                    continue;
                }
                $this->submit($content, $actor);
                ++$sent;
            } catch (LearningContentException|AccessEntitlementException) {
                ++$skipped;
            }
        }

        return ['sent' => $sent, 'skipped' => $skipped];
    }

    /**
     * Publishes several in-review items. Items the actor wrote are skipped, except for a Super Admin
     * (the top role may publish its own work; LearningContentManager enforces the same rule).
     *
     * @param list<string> $ids
     *
     * @return array{published: int, own: int, skipped: int}
     */
    public function bulkPublish(LearningContentType $type, array $ids, User $actor): array
    {
        $published = 0;
        $own = 0;
        $skipped = 0;
        foreach (\array_slice(array_values(array_unique($ids)), 0, 100) as $id) {
            try {
                $content = $this->requireInteractive($id, $type);
                $revision = $content->getCurrentRevision();
                if (LearningContentStatus::InReview !== $content->getStatus() || !$revision instanceof LearningContentRevision) {
                    ++$skipped;
                    continue;
                }
                if ($revision->getCreatedBy()->getId()->equals($actor->getId())
                    && !\in_array(UserRole::SuperAdmin->value, $actor->getRoles(), true)) {
                    ++$own;
                    continue;
                }
                $this->publish($content, $actor);
                ++$published;
            } catch (LearningContentException|AccessEntitlementException) {
                ++$skipped;
            }
        }

        return ['published' => $published, 'own' => $own, 'skipped' => $skipped];
    }

    public function submit(LearningContent $content, User $actor): void
    {
        $this->manager->submitForReview($content, $actor, 'interactive_submit_review');
    }

    public function publish(LearningContent $content, User $actor): void
    {
        if (null === $this->policies->findForContent($content->getId())) {
            $this->packages->setLearningContentAccessPolicy(
                $content,
                $actor,
                ResourceAccessClass::EntitlementRequired,
                'interactive_publish_policy',
            );
        }
        $this->manager->publish($content, $actor, 'interactive_publish');
    }

    public function unpublish(LearningContent $content, User $actor): void
    {
        $this->manager->returnToDraft($content, $actor, 'interactive_unpublish');
    }

    public function applySuggestedOutcome(LearningContent $content, User $actor): bool
    {
        $outcome = $this->publishedOutcome($content, $this->outcomeCatalog->suggestedCode($content));
        if (!$outcome instanceof CurriculumLearningOutcome) {
            return false;
        }

        return $this->bindOutcome($content, $actor, $outcome);
    }

    public function applyOutcomeCode(LearningContent $content, User $actor, string $code): bool
    {
        $outcome = $this->publishedOutcome($content, $code);
        if (!$outcome instanceof CurriculumLearningOutcome) {
            return false;
        }

        return $this->bindOutcome($content, $actor, $outcome);
    }

    public function requireInteractive(string $id, LearningContentType $type): LearningContent
    {
        if (!Uuid::isValid($id)) {
            throw LearningContentException::notFound();
        }
        $content = $this->contents->findOneById(Uuid::fromString($id));
        if (
            !$content instanceof LearningContent
            || $type !== $content->getContentType()
            || LearningContentScope::Platform !== $content->getScope()
        ) {
            throw LearningContentException::notFound();
        }

        return $content;
    }

    public static function simulationLifecycleOpen(LearningContent $content): bool
    {
        if (LearningContentType::Simulation !== $content->getContentType()) {
            return true;
        }
        $revision = $content->getCurrentRevision();
        if (!$revision instanceof LearningContentRevision) {
            return false;
        }
        try {
            return LearningContentDocument::fromArray($revision->getStructuredContent())->isInteractive();
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function row(LearningContent $content): array
    {
        $revision = $content->getCurrentRevision();
        $document = $this->document($revision);
        $interactive = $document instanceof LearningContentDocument && $document->isInteractive();
        $id = $content->getId()->toRfc4122();

        return [
            'id' => $id,
            'title' => $content->getTitle(),
            'subject' => $content->getSubject()->getName(),
            'grade' => $content->getGradeLevel()->value,
            'status' => $content->getStatus()->value,
            'status_label' => $this->statusLabel($content->getStatus()),
            'updated_at_label' => AdminSimulationsDraftLabels::updatedAt($content->getUpdatedAt()),
            'interactive' => $interactive,
            'preview_url' => $interactive ? '/etkinlik/'.$id.'/oynat' : null,
            'content_href' => '/yonetim/icerikler/'.$id,
            'can_submit' => $interactive && LearningContentStatus::Draft === $content->getStatus(),
            'can_publish' => $interactive && LearningContentStatus::InReview === $content->getStatus(),
            'author_id' => $revision instanceof LearningContentRevision ? $revision->getCreatedBy()->getId()->toRfc4122() : null,
            'can_unpublish' => LearningContentStatus::Published === $content->getStatus(),
        ];
    }

    private function document(?LearningContentRevision $revision): ?LearningContentDocument
    {
        if (!$revision instanceof LearningContentRevision) {
            return null;
        }
        try {
            return LearningContentDocument::fromArray($revision->getStructuredContent());
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    private function publishedOutcome(LearningContent $content, mixed $code): ?CurriculumLearningOutcome
    {
        if (!\is_string($code) || '' === $code) {
            return null;
        }
        foreach ($this->outcomes->findByCodesWithPlacement([$code]) as $outcome) {
            if ($this->outcomeBindable($content, $outcome)) {
                return $outcome;
            }
        }

        return null;
    }

    /**
     * @return list<array{code: string, label: string}>
     */
    private function publishedOutcomeChoices(LearningContent $content): array
    {
        $choices = [];
        foreach ($this->outcomes->findActiveOrderedForSubject($content->getSubject()) as $outcome) {
            if (!$this->outcomeBindable($content, $outcome)) {
                continue;
            }
            $choices[] = [
                'code' => $outcome->getCode(),
                'label' => $outcome->getCode().' — '.mb_substr($outcome->getDescription(), 0, 80),
            ];
        }

        return $choices;
    }

    private function outcomeBindable(LearningContent $content, CurriculumLearningOutcome $outcome): bool
    {
        $program = $outcome->getCurriculumProgram();

        return CurriculumContentStatus::Active === $outcome->getStatus()
            && CurriculumStatus::Published === $program->getStatus()
            && $program->getSubject()->getId()->equals($content->getSubject()->getId());
    }

    private function bindOutcome(LearningContent $content, User $actor, CurriculumLearningOutcome $outcome): bool
    {
        $revision = $content->getCurrentRevision();
        if (!$revision instanceof LearningContentRevision || $revision->isSealed()) {
            return false;
        }
        $this->manager->alignOutcomes(
            $revision,
            $actor,
            [['learningOutcome' => $outcome, 'isPrimary' => true]],
            'interactive_outcome_bind',
        );

        return true;
    }

    private function statusLabel(LearningContentStatus $status): string
    {
        return match ($status) {
            LearningContentStatus::Draft => 'Taslak',
            LearningContentStatus::InReview => 'İncelemede',
            LearningContentStatus::Published => 'Yayında',
            LearningContentStatus::Archived => 'Arşiv',
        };
    }
}
